import React, { useEffect, useMemo, useRef, useState } from 'react';
import ConfirmDialog from './ui/ConfirmDialog';
import {
	Box,
	Stack,
	Typography,
	Select,
	MenuItem,
	Chip,
	IconButton,
	Button,
	CircularProgress,
	Tooltip,
	ToggleButton,
	ToggleButtonGroup,
	Switch,
	TextField,
	Collapse,
	Divider,
	Snackbar,
	Drawer,
	Checkbox,
	Modal,
	Menu,
} from '../ui';
import InfoOutlinedIcon from '@mui/icons-material/InfoOutlined';
import ReplayIcon from '@mui/icons-material/Replay';
import CloseIcon from '@mui/icons-material/Close';
import CheckCircleIcon from '@mui/icons-material/CheckCircle';
import ErrorOutlineIcon from '@mui/icons-material/ErrorOutline';
import DeleteOutlineIcon from '@mui/icons-material/DeleteOutline';
import ArchiveIcon from '@mui/icons-material/ArchiveOutlined';
import UnarchiveIcon from '@mui/icons-material/UnarchiveOutlined';
import AddIcon from '@mui/icons-material/Add';
import PrintIcon from '@mui/icons-material/Print';
import ReceiptLongIcon from '@mui/icons-material/ReceiptLong';
import TuneIcon from '@mui/icons-material/Tune';
import ContentCopyIcon from '@mui/icons-material/ContentCopy';
import StorefrontIcon from '@mui/icons-material/Storefront';
import LaunchIcon from '@mui/icons-material/Launch';
import QrCode2Icon from '@mui/icons-material/QrCode2';
import VolumeUpIcon from '@mui/icons-material/VolumeUp';
import VolumeOffIcon from '@mui/icons-material/VolumeOff';
import PauseCircleOutlineIcon from '@mui/icons-material/PauseCircleOutline';
import { tokens } from '../theme';
import { copyToClipboard } from '../lib/copy-text';
import { api } from '../api/client';
import { BillSheet, ModifierSheet, canTakePayment, counterOrderDue } from './POSView';
import { useSyncRevision } from '../lib/useSync';
import { useToast } from './Toast';
import { ADJUST_REASONS, adjustmentLabel, reasonText } from '../lib/adjustments';
import { printDoc, esc } from '../lib/print';
import { printReceipt } from '../lib/printReceipt';
import { priceNumber } from '../lib/numbers';
import Page from './ui/Page';
import PageHeader from './ui/PageHeader';
import EmptyState from './ui/EmptyState';
import Card from './ui/Card';
import { ListSkeleton } from './ui/Skeletons';
import PageTour from './PageTour';
import useHashTab from '../lib/useHashTab';
import { useFindOpen } from '../lib/findSetting';
import { __, _n, sprintf, tx } from '../lib/i18n';
import { tenderLabel, tenderWord, stationLabel, sourceLabel, emailTypeLabel } from '../lib/orderLabels';

// Prominent "how customers order online" panel — the link + QR to share, or a
// one-click create if the ordering page doesn't exist yet. Makes the online
// channel discoverable (the board itself only shows orders once they arrive).
// The new-order sound: three short tones made in the browser (no sound file to
// load). It also announces itself as an event, so add-ons can hook their own
// signal (a light, a louder bell) to the same moment.
const SOUND_KEY = 'dinekit_order_sound';
export function newOrderSound() {
	try {
		window.dispatchEvent( new CustomEvent( 'dinekit:new-order-sound' ) );
		const Ctx = window.AudioContext || window.webkitAudioContext;
		if ( ! Ctx ) {
			return;
		}
		const ctx = new Ctx();
		[ 0, 0.22, 0.44 ].forEach( ( at, i ) => {
			const osc = ctx.createOscillator();
			const gain = ctx.createGain();
			osc.type = 'sine';
			osc.frequency.value = 2 === i ? 1175 : 880;
			gain.gain.setValueAtTime( 0.0001, ctx.currentTime + at );
			gain.gain.exponentialRampToValueAtTime( 0.35, ctx.currentTime + at + 0.02 );
			gain.gain.exponentialRampToValueAtTime( 0.0001, ctx.currentTime + at + 0.18 );
			osc.connect( gain );
			gain.connect( ctx.destination );
			osc.start( ctx.currentTime + at );
			osc.stop( ctx.currentTime + at + 0.2 );
		} );
		window.setTimeout( () => { ctx.close().catch( () => {} ); }, 1200 );
	} catch ( e ) {
		// No sound on this device: the on-screen notice still shows.
	}
}

function ShareOrdering() {
	const [ url, setUrl ] = useState( null ); // null = loading, '' = none yet, string = the page URL
	const [ orderingOn, setOrderingOn ] = useState( true );
	const [ qr, setQr ] = useState( '' );
	const [ creating, setCreating ] = useState( false );
	const [ copied, setCopied ] = useState( false );

	useEffect( () => {
		const load = () => api.getDashboard()
			.then( ( d ) => { setUrl( d.orderPageUrl || '' ); setOrderingOn( !! d.orderingOn ); } )
			.catch( () => setUrl( '' ) );
		load();
		// Choosing a different online ordering page in settings updates this link straight away.
		window.addEventListener( 'dinekit:order-page', load );
		return () => window.removeEventListener( 'dinekit:order-page', load );
	}, [] );
	useEffect( () => {
		if ( url ) {
			api.getQr( url ).then( ( r ) => setQr( r.svg ) ).catch( () => {} );
		}
	}, [ url ] );

	const create = () => {
		setCreating( true );
		api.createSetupPage( 'order' )
			.then( ( r ) => setUrl( r.page || '' ) )
			.finally( () => setCreating( false ) );
	};
	const copy = () => {
		if ( url ) {
			copyToClipboard( url ).then( () => { setCopied( true ); setTimeout( () => setCopied( false ), 1500 ); } );
		}
	};

	if ( url === null ) {
		return null; // Don't flash while loading.
	}

	return (
		<Card sx={ { mb: 2, p: 2 } }>
			<Stack direction="row" alignItems="center" spacing={ 2 } flexWrap="wrap" useFlexGap>
				<Box sx={ { width: 40, height: 40, borderRadius: '10px', bgcolor: tokens.accentSoft, color: tokens.accent, display: 'flex', alignItems: 'center', justifyContent: 'center', flexShrink: 0 } }>
					<StorefrontIcon />
				</Box>
				<Box sx={ { flex: 1, minWidth: 220 } }>
					<Typography sx={ { fontWeight: 700, fontSize: 14, color: tokens.ink } }>{ __( 'Your online ordering page' ) }</Typography>
					<Typography sx={ { fontSize: 12.5, color: tokens.muted } }>
						{ __( 'Share this link (or the QR) so customers can order takeaway & delivery — orders land on the board below.' ) }
					</Typography>
				</Box>
				{ url ? (
					<Stack direction="row" spacing={ 1 } alignItems="center" flexWrap="wrap" useFlexGap>
						<Box sx={ { maxWidth: 340, minWidth: 0, px: 1.25, py: 0.75, border: `1px solid ${ tokens.border }`, borderRadius: '8px', bgcolor: tokens.soft, fontSize: 12.5, color: tokens.ink2, fontFamily: 'monospace', overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' } }>
							{ url }
						</Box>
						<Button size="small" variant="outlined" startIcon={ <ContentCopyIcon fontSize="small" /> } onClick={ copy }>
							{ copied ? __( 'Copied' ) : __( 'Copy' ) }
						</Button>
						<Button size="small" variant="outlined" component="a" href={ url } target="_blank" startIcon={ <LaunchIcon fontSize="small" /> }>
							{ __( 'Preview' ) }
						</Button>
						<Tooltip title={ __( 'Print a QR poster (QR Code screen)' ) }>
							<IconButton size="small" onClick={ () => { window.location.hash = '#/qr'; } } sx={ { color: tokens.muted } }>
								<QrCode2Icon />
							</IconButton>
						</Tooltip>
						{ qr && (
							<Box
								sx={ { width: 44, height: 44, '& svg': { width: '100%', height: '100%', display: 'block' } } }
								dangerouslySetInnerHTML={ { __html: qr } }
							/>
						) }
					</Stack>
				) : (
					<Button variant="contained" disabled={ creating } onClick={ create }>
						{ creating ? __( 'Creating…' ) : __( 'Create ordering page' ) }
					</Button>
				) }
			</Stack>
			{ url && ! orderingOn && (
				<Typography sx={ { mt: 1, fontSize: 12.5, color: tokens.amber, fontWeight: 600 } }>
					{ __( '⚠ Online ordering is currently off — turn it on via the gear (Ordering settings) so customers can check out.' ) }
				</Typography>
			) }
		</Card>
	);
}

const O_STATUS = [
	{ key: 'open', label: __( 'Open tab' ), fg: tokens.violet, bg: tokens.violetSoft },
	{ key: 'sent', label: __( 'Sent to kitchen' ), fg: tokens.accentDark, bg: tokens.accentSoft },
	{ key: 'new', label: __( 'New' ), fg: tokens.accentDark, bg: tokens.accentSoft },
	{ key: 'preparing', label: __( 'Preparing' ), fg: tokens.amber, bg: tokens.amberSoft },
	{ key: 'ready', label: __( 'Ready' ), fg: tokens.green, bg: tokens.greenSoft },
	{ key: 'out_for_delivery', label: __( 'Out for delivery' ), fg: tokens.violet, bg: tokens.violetSoft },
	{ key: 'delivered', label: __( 'Delivered' ), fg: tokens.muted, bg: tokens.soft },
	{ key: 'completed', label: __( 'Completed' ), fg: tokens.muted, bg: tokens.soft },
	{ key: 'cancelled', label: __( 'Cancelled' ), fg: tokens.red, bg: tokens.redSoft },
];
const meta = ( k ) => O_STATUS.find( ( s ) => s.key === k ) || O_STATUS[ 0 ];

// Payment status → label + tint for the card chip.
const PAYMENT = {
	paid: { label: __( 'Paid' ), fg: tokens.green, bg: tokens.greenSoft },
	authorized: { label: __( 'Card held' ), fg: tokens.amber, bg: tokens.amberSoft },
	pending: { label: __( 'Awaiting payment' ), fg: tokens.muted, bg: tokens.soft },
	refunded: { label: __( 'Refunded' ), fg: tokens.red, bg: tokens.redSoft },
	part_refunded: { label: __( 'Part-refunded' ), fg: tokens.amber, bg: tokens.amberSoft },
	released: { label: __( 'Hold released' ), fg: tokens.muted, bg: tokens.soft },
	on_collection: { label: __( 'Pay on collection' ), fg: tokens.muted2, bg: tokens.soft },
	unpaid: { label: __( 'Unpaid' ), fg: tokens.muted2, bg: tokens.soft },
};

// Group orders (already newest-first) under Today / Yesterday / date headings.
const todayIso = () => {
	const d = new Date();
	const p = ( n ) => ( n < 10 ? '0' : '' ) + n;
	return d.getFullYear() + '-' + p( d.getMonth() + 1 ) + '-' + p( d.getDate() );
};
// "Sat 2 Aug" for a scheduled pre-order's day.
const fmtWhenDate = ( iso ) => new Date( iso + 'T12:00:00' ).toLocaleDateString( undefined, { weekday: 'short', day: 'numeric', month: 'short' } );

// Where an order came from — one stream, clear provenance. Keys line up with
// the server's source/channel stamps (online checkout, table QR, till tab,
// staff-entered phone/counter order).
const CHANNELS = [
	{ key: 'online', label: __( '🌐 Online' ), chip: __( 'Online' ), fg: '#4f46e5', bg: '#eef2ff' },
	{ key: 'qr', label: __( '📱 QR table' ), chip: __( 'QR table' ), fg: '#0369a1', bg: '#e0f2fe' },
	{ key: 'till', label: __( '🍽 Till tabs' ), chip: __( 'Till' ), fg: '#92400e', bg: '#fef3c7' },
	{ key: 'phone', label: __( '📞 Phone / counter' ), chip: __( 'Phone' ), fg: '#065f46', bg: '#d1fae5' },
];
const orderChannel = ( o ) => {
	if ( o.source === 'online' ) {
		return 'online';
	}
	if ( o.source === 'qr' ) {
		return 'qr';
	}
	if ( o.channel === 'dine_in' ) {
		return 'till';
	}
	return 'phone';
};
const channelMeta = ( key ) => CHANNELS.find( ( c ) => c.key === key );

const dayLabel = ( iso ) => {
	if ( ! iso ) {
		return __( 'Earlier' );
	}
	const d = new Date( iso );
	const now = new Date();
	const y = new Date( now );
	y.setDate( now.getDate() - 1 );
	const same = ( a, b ) => a.toDateString() === b.toDateString();
	if ( same( d, now ) ) {
		return __( 'Today' );
	}
	if ( same( d, y ) ) {
		return __( 'Yesterday' );
	}
	return d.toLocaleDateString( undefined, { weekday: 'short', day: 'numeric', month: 'short' } );
};
const groupByDay = ( list ) => {
	// Pre-orders live under the day the KITCHEN needs them, not the day they
	// were placed — a "for tomorrow" order sitting inside "Today · 10" is how
	// something gets cooked a day early in a rush. Future days get their own
	// unmissable "📅 Scheduled — …" groups pinned on top (soonest first); on
	// its actual day a pre-order flows into "Today" like any other order.
	const today = todayIso();
	const scheduled = {};
	const groups = [];
	let last = null;
	list.forEach( ( o ) => {
		if ( o.whenDate && o.whenDate > today ) {
			( scheduled[ o.whenDate ] = scheduled[ o.whenDate ] || [] ).push( o );
			return;
		}
		const label = dayLabel( o.whenDate === today ? o.whenDate + 'T12:00:00' : o.placed );
		if ( ! last || last.label !== label ) {
			last = { label, orders: [] };
			groups.push( last );
		}
		last.orders.push( o );
	} );
	const tmr = ( () => {
		const d = new Date( today + 'T12:00:00' );
		d.setDate( d.getDate() + 1 );
		const p = ( n ) => ( n < 10 ? '0' : '' ) + n;
		return d.getFullYear() + '-' + p( d.getMonth() + 1 ) + '-' + p( d.getDate() );
	} )();
	const future = Object.keys( scheduled ).sort().map( ( iso ) => ( {
		label: iso === tmr ? __( '📅 Scheduled — tomorrow' ) : sprintf( __( '📅 Scheduled — %s' ), fmtWhenDate( iso ) ),
		scheduled: true,
		orders: scheduled[ iso ].sort( ( a, b ) => ( a.when || '' ) < ( b.when || '' ) ? -1 : 1 ),
	} ) );
	return [ ...future, ...groups ];
};

export default function OrdersView() {
	const [ orders, setOrders ] = useState( [] );
	const [ archived, setArchived ] = useState( null ); // Loaded lazily when the tab opens.
	const [ loading, setLoading ] = useState( true );
	const [ tab, setTab ] = useHashTab( 'orders', [ 'active', 'done', 'all', 'archived' ], 'active' ); // URL-backed so refresh keeps the tab
	const [ cur, setCur ] = useState( { symbol: '£', position: 'before' } );
	const [ settingsOpen, setSettingsOpen ] = useState( false );
	// "Find a setting" opens the settings panel for a setting that lives in it.
	useFindOpen( 'orders-settings', () => setSettingsOpen( true ) );
	// Changing settings needs the Settings permission (Access Control).
	const canSettings = ! window.DINEKIT || ! window.DINEKIT.caps || !! window.DINEKIT.caps.settings;
	const [ adding, setAdding ] = useState( false );
	const [ detail, setDetail ] = useState( null ); // Order shown in the detail drawer.
	const [ payFor, setPayFor ] = useState( null ); // Order open on the payment sheet.
	const [ servicePct, setServicePct ] = useState( 0 ); // Venue default, loaded when the payment sheet opens.
	const openPayment = ( o ) => {
		setDetail( null );
		setPayFor( o );
		api.getState().then( ( s ) => setServicePct( Number( s && s.servicePct ) || 0 ) ).catch( () => {} );
	};
	const paymentUpdated = ( o ) => {
		setPayFor( o );
		setOrders( ( os ) => os.map( ( x ) => ( x.id === o.id ? o : x ) ) );
	};

	const toast = useToast();
	const knownIds = useRef( null ); // ids seen so far — announces genuinely NEW arrivals

	// Pause online ordering (a swamped kitchen), and the usual prep time for
	// the "Ready in" choice when accepting.
	const [ ordCfg, setOrdCfg ] = useState( null );
	useEffect( () => { api.getOrderSettings().then( setOrdCfg ).catch( () => {} ); }, [] );
	const pausedUntil = ordCfg && Number( ordCfg.paused_until ) * 1000 > Date.now() ? Number( ordCfg.paused_until ) : 0;
	const pausedOpenEnded = pausedUntil >= 4102444800;
	const [ pauseAnchor, setPauseAnchor ] = useState( null );
	const setPause = ( mins ) => {
		setPauseAnchor( null );
		api.saveOrderSettings( { pause_mins: mins } ).then( setOrdCfg ).catch( ( e ) => toast.error( e.message || __( 'Could not change that.' ) ) );
	};
	// A sound when an online order arrives. Chosen per device: the tablet by
	// the pass wants it, the office laptop may not.
	const [ soundOn, setSoundOn ] = useState( () => {
		try { return '1' === window.localStorage.getItem( SOUND_KEY ); } catch ( e ) { return false; }
	} );
	const soundRef = useRef( soundOn );
	const toggleSound = () => {
		const next = ! soundOn;
		setSoundOn( next );
		soundRef.current = next;
		try { window.localStorage.setItem( SOUND_KEY, next ? '1' : '0' ); } catch ( e ) { /* still on for this visit */ }
		if ( next ) {
			newOrderSound(); // So they hear what it sounds like (and the browser allows it from now on).
		}
	};
	// "Ready in" minutes picked per waiting order (empty = the usual time).
	const [ readyPick, setReadyPick ] = useState( {} );
	// Rejecting voids/refunds the payment, so it needs the refunds permission
	// (a runner has 'orders' but not this). Offering the button to someone the
	// server will refuse just turns a permission into a mystery.
	const canVoid = ! window.DINEKIT || ! window.DINEKIT.caps || !! window.DINEKIT.caps.refunds;

	useEffect( () => {
		Promise.all( [ api.getOrders(), api.getSettings() ] )
			.then( ( [ list, settings ] ) => {
				setOrders( list || [] );
				knownIds.current = new Set( ( list || [] ).map( ( o ) => o.id ) );
				setCur( { symbol: settings.currency || '£', position: settings.currencyPosition || 'before' } );
			} )
			.finally( () => setLoading( false ) );
	}, [] );

	// LIVE board: the sync heartbeat says "orders changed somewhere" → refetch,
	// and announce anything genuinely new so the person watching doesn't have
	// to spot a list getting longer.
	const ordersRev = useSyncRevision( 'orders' );
	useEffect( () => {
		if ( ordersRev === 0 || knownIds.current === null ) {
			return; // First load handles itself.
		}
		api.getOrders().then( ( list ) => {
			const next = list || [];
			const fresh = next.filter( ( o ) => ! knownIds.current.has( o.id ) );
			if ( soundRef.current && fresh.some( ( o ) => 'dine_in' !== o.channel ) ) {
				newOrderSound();
			}
			setOrders( next );
			knownIds.current = new Set( next.map( ( o ) => o.id ) );
			fresh.slice( 0, 3 ).forEach( ( o ) => {
				const cm = channelMeta( orderChannel( o ) );
				toast.info(
					sprintf( __( 'New %1$s order #%2$s' ), cm ? cm.chip.toLowerCase() : '', o.number ),
					o.whenDate ? sprintf( __( 'Pre-order for %1$s · %2$s' ), fmtWhenDate( o.whenDate ), o.when ) : sprintf( _n( '%d item', '%d items', ( o.items || [] ).length ), ( o.items || [] ).length )
				);
			} );
		} ).catch( () => {} );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ ordersRev ] );

	// The browser tab itself reports the live workload — a glance at a
	// background tab answers "anything waiting?".
	const activeForTitle = orders.filter( ( o ) => [ 'new', 'preparing', 'ready' ].includes( o.status ) ).length;
	useEffect( () => {
		const base = document.title.replace( /^\(\d+\)\s*/, '' );
		document.title = activeForTitle > 0 ? `(${ activeForTitle }) ${ base }` : base;
		return () => { document.title = document.title.replace( /^\(\d+\)\s*/, '' ); };
	}, [ activeForTitle ] );

	useEffect( () => {
		if ( tab === 'archived' && archived === null ) {
			api.getOrders( true ).then( ( list ) => setArchived( list || [] ) );
		}
	}, [ tab, archived ] );

	const money = ( n ) => {
		const v = priceNumber( n ).toFixed( 2 );
		return cur.position === 'after' ? `${ v }${ cur.symbol }` : `${ cur.symbol }${ v }`;
	};

	const patchLocal = ( id, changes ) =>
		setOrders( ( os ) => os.map( ( o ) => ( o.id === id ? { ...o, ...changes } : o ) ) );

	const setStatus = ( id, status ) => {
		const was = orders.find( ( o ) => o.id === id );
		patchLocal( id, { status } );
		api.updateOrder( id, { status } ).catch( ( e ) => {
			patchLocal( id, { status: ( was && was.status ) || 'new' } );
			toast.error( e.message || __( 'Could not change that order.' ) );
		} );
	};
	const moveReady = ( id, add ) => {
		api.updateOrder( id, { action: 'ready_time', add } )
			.then( ( o ) => {
				if ( o ) {
					patchLocal( id, o );
					toast.success( sprintf( __( 'Now ready about %s' ), o.readyLabel ), o.email ? __( 'The guest has been told by email.' ) : '' );
				}
			} )
			.catch( ( e ) => toast.error( e.message || __( 'Could not change that order.' ) ) );
	};
	const accept = ( id ) => {
		const was = orders.find( ( o ) => o.id === id );
		const mins = Number( readyPick[ id ] ) || 0;
		patchLocal( id, { status: 'preparing' } );
		api.updateOrder( id, mins ? { action: 'accept', readyMins: mins } : { action: 'accept' } )
			.then( ( o ) => o && patchLocal( id, o ) )
			.catch( ( e ) => {
				// Not accepted (e.g. the card payment failed): put it back as waiting.
				patchLocal( id, { status: ( was && was.status ) || 'new' } );
				toast.error( __( 'Order not accepted' ), e.message || __( 'Could not accept that order.' ) );
			} );
	};
	const reject = ( id ) => {
		const was = orders.find( ( o ) => o.id === id );
		patchLocal( id, { status: 'cancelled' } );
		api.updateOrder( id, { action: 'reject' } )
			.then( ( o ) => o && patchLocal( id, o ) )
			.catch( ( e ) => {
				// Put the order back. An optimistic "cancelled" the server refused
				// otherwise reads as done until someone reloads and finds it live.
				patchLocal( id, { status: ( was && was.status ) || 'new' } );
				toast.error( e.message || __( 'Could not reject that order.' ) );
			} );
	};
	const archive = ( id ) => {
		setOrders( ( os ) => os.filter( ( o ) => o.id !== id ) );
		setArchived( ( a ) => ( a === null ? a : null ) ); // Force reload next time the tab opens.
		api.updateOrder( id, { archived: true } );
	};
	const restore = ( id ) => {
		setArchived( ( a ) => ( a || [] ).filter( ( o ) => o.id !== id ) );
		api.updateOrder( id, { archived: false } ).then( () => api.getOrders().then( ( l ) => setOrders( l || [] ) ) );
	};
	const resend = ( id ) => {
		api.updateOrder( id, { action: 'resend' } ).then( ( o ) => {
			if ( o ) {
				patchLocal( id, o );
				setDetail( ( d ) => ( d && d.id === id ? o : d ) );
			}
		} );
	};
	const refund = ( id, lines, why = {} ) => {
		const body = { action: 'refund', ...( lines && lines.length ? { lines } : {} ), ...why };
		api.updateOrder( id, body )
			.then( ( o ) => o && patchLocal( id, o ) )
			.catch( ( e ) => toast.error( __( 'Refund not made' ), ( e && e.message ) || __( 'Could not refund that order.' ) ) );
	};

	// History tabs are day-scoped: Completed/All/Archived would otherwise grow
	// into an endless scroll. Active is never scoped — live work is live work.
	// Defaults: All opens on yesterday (today's story lives in Active +
	// Completed), Completed/Archived on today. 'all' = no day filter.
	const isoDayOffset = ( n ) => {
		const d = new Date();
		d.setDate( d.getDate() + n );
		const p = ( x ) => ( x < 10 ? '0' : '' ) + x;
		return d.getFullYear() + '-' + p( d.getMonth() + 1 ) + '-' + p( d.getDate() );
	};
	const [ dayFilter, setDayFilter ] = useState( { done: isoDayOffset( 0 ), all: isoDayOffset( -1 ), archived: isoDayOffset( 0 ) } );
	const dayScoped = [ 'done', 'all', 'archived' ].includes( tab );
	const curDay = dayFilter[ tab ];
	const setDay = ( v ) => setDayFilter( ( f ) => ( { ...f, [ tab ]: v } ) );
	const stepDay = ( n ) => {
		const base = curDay && curDay !== 'all' ? curDay : isoDayOffset( 0 );
		const d = new Date( base + 'T12:00:00' );
		d.setDate( d.getDate() + n );
		const p = ( x ) => ( x < 10 ? '0' : '' ) + x;
		setDay( d.getFullYear() + '-' + p( d.getMonth() + 1 ) + '-' + p( d.getDate() ) );
	};
	// The day an order belongs to on the board: its scheduled day when it has
	// one, else the day it was placed — matches the group headings.
	const effectiveDay = ( o ) => o.whenDate || String( o.placed || '' ).slice( 0, 10 );

	// Channel focus: one stream stays one stream, but "just the website
	// orders" is one tap. Remembered per device (a front-desk tablet can live
	// on Online while the till lives on All).
	const [ channel, setChannel ] = useState( () => {
		try {
			return window.localStorage.getItem( 'dinekit_orders_channel' ) || 'all';
		} catch ( e ) {
			return 'all';
		}
	} );
	const pickChannel = ( v ) => {
		setChannel( v );
		try {
			window.localStorage.setItem( 'dinekit_orders_channel', v );
		} catch ( e ) { /* private mode — fine, just not remembered */ }
	};

	const filtered = useMemo( () => {
		let list;
		if ( tab === 'archived' ) {
			list = archived || [];
		} else if ( tab === 'active' ) {
			list = orders.filter( ( o ) => [ 'open', 'sent', 'new', 'preparing', 'ready', 'out_for_delivery' ].includes( o.status ) );
		} else if ( tab === 'done' ) {
			list = orders.filter( ( o ) => [ 'completed', 'cancelled', 'delivered' ].includes( o.status ) );
		} else {
			list = orders;
		}
		if ( dayScoped && curDay && curDay !== 'all' ) {
			list = list.filter( ( o ) => effectiveDay( o ) === curDay );
		}
		return channel === 'all' ? list : list.filter( ( o ) => orderChannel( o ) === channel );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ orders, archived, tab, channel, dayScoped, curDay ] );

	// Live per-channel counts for the current status tab (pre-channel-filter).
	const channelCounts = useMemo( () => {
		const base = tab === 'archived' ? ( archived || [] )
			: tab === 'active' ? orders.filter( ( o ) => [ 'open', 'sent', 'new', 'preparing', 'ready', 'out_for_delivery' ].includes( o.status ) )
				: tab === 'done' ? orders.filter( ( o ) => [ 'completed', 'cancelled', 'delivered' ].includes( o.status ) )
					: orders;
		const counts = { all: base.length };
		CHANNELS.forEach( ( c ) => { counts[ c.key ] = 0; } );
		base.forEach( ( o ) => { counts[ orderChannel( o ) ]++; } );
		return counts;
	}, [ orders, archived, tab ] );

	const groups = useMemo( () => groupByDay( filtered ), [ filtered ] );

	// Scheduled groups fold away during service — EXCEPT while one still holds
	// an unaccepted order (hiding a "New" pre-order is how it never gets
	// accepted). A manual toggle wins either way.
	const [ schedOpen, setSchedOpen ] = useState( {} ); // label → true/false override
	const schedExpanded = ( g ) => {
		if ( schedOpen[ g.label ] !== undefined ) {
			return schedOpen[ g.label ];
		}
		return g.orders.some( ( o ) => o.status === 'new' ); // needs action → open
	};
	const activeCount = orders.filter( ( o ) => [ 'open', 'sent', 'new', 'preparing', 'ready', 'out_for_delivery' ].includes( o.status ) ).length;

	const markPrinted = ( id, station ) => {
		patchLocal( id, { printed: new Date().toISOString() } );
		api.updateOrder( id, { action: 'printed', station } ).then( ( o ) => o && patchLocal( id, o ) );
	};

	// Print a kitchen/bar ticket. `station` = 'kitchen' | 'bar' | 'all'; items are
	// grouped by their prep station so each pass only gets what it makes.
	const printTicket = ( o, station = 'all' ) => {
		const stationOf = ( li ) => ( li.station === 'bar' ? 'bar' : 'kitchen' );
		const wanted = o.items.filter( ( li ) => station === 'all' || stationOf( li ) === station );
		if ( ! wanted.length ) {
			return;
		}
		// A kitchen ticket: dishes in the kitchen's language when one is chosen.
		const kw = ( s ) => ( o.kitchenWords && s && o.kitchenWords[ s ] ) || s;
		const line = ( li ) => {
			let s = '<div class="dinekit-row"><span><strong>' + li.qty + '×</strong> ' + esc( kw( li.title ) ) +
				( li.priceLabel ? ' (' + esc( kw( li.priceLabel ) ) + ')' : '' ) + '</span></div>';
			const mods = ( li.chosen || [] ).map( ( c ) => kw( c.label ) ).concat( ( li.removed || [] ).map( ( r ) => sprintf( __( 'no %s' ), kw( r ) ) ) );
			if ( mods.length ) {
				s += '<div style="font-size:13px;color:#64748b;padding:2px 0 6px 16px">' + esc( mods.join( ', ' ) ) + '</div>';
			}
			return s;
		};
		let body = '<h1>' + esc( sprintf( __( 'Order #%s' ), o.number ) ) + '</h1>';
		body += '<p class="dinekit-sub">' + esc( o.name ) + ( o.phone ? ' · ' + esc( o.phone ) : '' ) +
			' · ' + ( o.whenDate ? esc( fmtWhenDate( o.whenDate ) ) + ' · ' + esc( o.when ) : ( o.when === 'asap' ? esc( __( 'ASAP' ) ) : esc( o.when ) ) ) + '</p>';
		const stations = station === 'all' ? [ 'kitchen', 'bar' ] : [ station ];
		stations.forEach( ( st ) => {
			const rows = wanted.filter( ( li ) => stationOf( li ) === st );
			if ( ! rows.length ) {
				return;
			}
			if ( station === 'all' && wanted.some( ( li ) => stationOf( li ) !== st ) ) {
				body += '<h2 style="font-size:15px;text-transform:uppercase;letter-spacing:.06em;margin:14px 0 4px">' + esc( st === 'bar' ? __( 'Bar' ) : __( 'Kitchen' ) ) + '</h2>';
			}
			rows.forEach( ( li ) => { body += line( li ); } );
		} );
		// Round ticket notes typed at fire time ("no rush", "allergy seat 2").
		[ ...new Set( wanted.map( ( li ) => li.fnote ).filter( Boolean ) ) ].forEach( ( n ) => {
			body += '<p class="dinekit-flag">🔥 ' + esc( n ) + '</p>';
		} );
		if ( o.notes ) {
			body += '<p class="dinekit-flag">“' + esc( o.notes ) + '”</p>';
		}
		printDoc( station === 'all' ? sprintf( __( 'Order #%s' ), o.number ) : sprintf( __( 'Order #%1$s · %2$s' ), o.number, stationLabel( station ) ), body, {
			type: 'ticket', orderId: o.id, number: o.number, station,
		} ).then( ( printed ) => {
			if ( printed ) {
				markPrinted( o.id, station );
			} else {
				toast.error( __( 'The ticket was not printed. Check the printer (or allow pop-ups) and try again.' ) );
			}
		} );
	};

	if ( loading ) {
		return (
			<Page>
				<PageHeader
					title={ __( 'Orders' ) }
					subtitle={ __( 'Commission-free takeaway orders from your own site — you keep 100%.' ) }
				/>
				<ListSkeleton rows={ 5 } />
			</Page>
		);
	}

	return (
		<Page>
			<PageHeader
				title={ __( 'Orders' ) }
				subtitle={ __( 'Takeaway, collection & delivery — from your online page or taken by phone. You keep 100%, no commission.' ) }
				actions={
					<>
						<Chip
							icon={ <ReceiptLongIcon sx={ { fontSize: 14 } } /> }
							label={ sprintf( __( '%d active' ), activeCount ) }
							size="small"
							sx={ { height: 22, fontSize: 12, bgcolor: activeCount ? tokens.accentSoft : tokens.soft, color: activeCount ? tokens.accentDark : tokens.muted, fontWeight: 600 } }
						/>
						<Tooltip title={ soundOn ? __( 'Sound for new online orders is on (this device). Click to switch it off.' ) : __( 'Play a sound on this device when a new online order arrives' ) }>
							<IconButton
								aria-label={ __( 'Sound for new orders' ) }
								aria-pressed={ soundOn }
								data-dk="order-sound"
								onClick={ toggleSound }
								sx={ { border: `1px solid ${ tokens.border }`, borderRadius: 2, color: soundOn ? tokens.accent : tokens.muted } }
							>
								{ soundOn ? <VolumeUpIcon /> : <VolumeOffIcon /> }
							</IconButton>
						</Tooltip>
						{ ! pausedUntil && (
							<>
								<Button variant="outlined" startIcon={ <PauseCircleOutlineIcon /> } onClick={ ( e ) => setPauseAnchor( e.currentTarget ) } data-dk="order-pause">
									{ __( 'Pause ordering' ) }
								</Button>
								<Menu anchorEl={ pauseAnchor } open={ !! pauseAnchor } onClose={ () => setPauseAnchor( null ) } anchorOrigin={ { vertical: 'bottom', horizontal: 'right' } } transformOrigin={ { vertical: 'top', horizontal: 'right' } }>
									<Box sx={ { px: 2, pt: 1, pb: 0.5, maxWidth: 280, fontSize: 12.5, color: tokens.muted } }>
										{ __( 'Stops new online orders for a while when the kitchen is swamped. Orders you already have are not affected, and the till keeps working.' ) }
									</Box>
									{ [ 15, 30, 60 ].map( ( m ) => (
										<MenuItem key={ m } data-dk-pause={ m } onClick={ () => setPause( m ) } sx={ { fontSize: 13.5, fontWeight: 500 } }>{ sprintf( __( 'For %d minutes' ), m ) }</MenuItem>
									) ) }
									<MenuItem data-dk-pause="-1" onClick={ () => setPause( -1 ) } sx={ { fontSize: 13.5, fontWeight: 500 } }>{ __( 'Until I switch it back on' ) }</MenuItem>
								</Menu>
							</>
						) }
						{ canSettings && (
<Tooltip title={ __( 'Ordering settings & the public page' ) }>
							<IconButton
								aria-label={ __( 'Ordering settings' ) }
								aria-expanded={ settingsOpen }
								onClick={ () => setSettingsOpen( ( v ) => ! v ) }
								sx={ { border: `1px solid ${ tokens.border }`, borderRadius: 2, color: settingsOpen ? tokens.accent : tokens.muted } }
							>
								<TuneIcon />
							</IconButton>
						</Tooltip>
) }
						<Button variant="contained" startIcon={ <AddIcon /> } onClick={ () => setAdding( ( v ) => ! v ) }>
							{ __( 'New order' ) }
						</Button>
					</>
				}
			/>

			<PageTour
				id="orders"
				title={ __( 'Commission-free takeaway orders' ) }
				points={ [
					__( 'Orders from your site land here live; move them New → Preparing → Ready → Completed.' ),
					__( '“New order” takes a phone/walk-in order; print a kitchen ticket from each card.' ),
					__( 'The gear opens ordering settings & the public order page. You keep 100% — no commission.' ),
				] }
			/>

			{ !! pausedUntil && (
				<Card sx={ { p: 2, mb: 2, bgcolor: tokens.amberSoft, border: `1px solid ${ tokens.amber }` } }>
					<Stack direction={ { xs: 'column', sm: 'row' } } spacing={ 1.5 } alignItems={ { sm: 'center' } } data-dk="order-paused">
						<Box sx={ { flex: 1 } }>
							<Typography sx={ { fontWeight: 700, fontSize: 14.5, color: tokens.ink } }>
								{ pausedOpenEnded
									? __( 'Online ordering is paused until you switch it back on' )
									: sprintf( __( 'Online ordering is paused until %s' ), new Date( pausedUntil * 1000 ).toLocaleTimeString( [], { hour: '2-digit', minute: '2-digit' } ) ) }
							</Typography>
							<Typography sx={ { fontSize: 13, color: tokens.ink2 } }>
								{ __( 'Guests can still see your menu, and are asked to try again later. The till and table orders carry on as normal.' ) }
							</Typography>
						</Box>
						<Button variant="contained" onClick={ () => setPause( 0 ) } data-dk="order-resume">{ __( 'Take orders again' ) }</Button>
					</Stack>
				</Card>
			) }

			<ShareOrdering />

			<Collapse in={ settingsOpen } unmountOnExit>
				<OrderSettings />
			</Collapse>

			<Modal open={ adding } onClose={ () => setAdding( false ) } sx={ { maxWidth: 1060, width: '96vw' } }>
				{ adding && (
					<NewOrder
						money={ money }
						onCancel={ () => setAdding( false ) }
						onCreated={ ( order ) => { setOrders( ( os ) => [ order, ...os ] ); setAdding( false ); setTab( 'active' ); } }
					/>
				) }
			</Modal>

			<ToggleButtonGroup size="small" exclusive value={ tab } onChange={ ( e, v ) => v && setTab( v ) } sx={ { mb: 1.25 } }>
				<ToggleButton value="active">{ __( 'Active' ) }</ToggleButton>
				<ToggleButton value="done">{ __( 'Completed' ) }</ToggleButton>
				<ToggleButton value="all">{ __( 'All' ) }</ToggleButton>
				<ToggleButton value="archived">{ __( 'Archived' ) }</ToggleButton>
			</ToggleButtonGroup>

			{ /* Day navigator for the history tabs — step, jump or open the floodgates. */ }
			{ dayScoped && (
				<Stack direction="row" spacing={ 0.75 } alignItems="center" flexWrap="wrap" useFlexGap sx={ { mb: 1.25 } }>
					<IconButton size="small" onClick={ () => stepDay( -1 ) } disabled={ curDay === 'all' } sx={ { border: `1px solid ${ tokens.border }`, borderRadius: 2 } } title={ __( 'Previous day' ) }>
						<Typography component="span" sx={ { fontSize: 14, lineHeight: 1 } }>◀</Typography>
					</IconButton>
					<TextField
						type="date"
						size="small"
						value={ curDay === 'all' ? '' : ( curDay || '' ) }
						onChange={ ( e ) => setDay( e.target.value || 'all' ) }
						sx={ { width: 170 } }
					/>
					<IconButton size="small" onClick={ () => stepDay( 1 ) } disabled={ curDay === 'all' } sx={ { border: `1px solid ${ tokens.border }`, borderRadius: 2 } } title={ __( 'Next day' ) }>
						<Typography component="span" sx={ { fontSize: 14, lineHeight: 1 } }>▶</Typography>
					</IconButton>
					{ [ [ __( 'Today' ), isoDayOffset( 0 ) ], [ __( 'Yesterday' ), isoDayOffset( -1 ) ], [ __( 'All days' ), 'all' ] ].map( ( [ lab, v ] ) => (
						<Chip
							key={ lab }
							label={ lab }
							size="small"
							onClick={ () => setDay( v ) }
							sx={ { fontWeight: 700, cursor: 'pointer', bgcolor: curDay === v ? tokens.accentSoft : tokens.surface, color: curDay === v ? tokens.accentDark : tokens.muted, border: `1px solid ${ curDay === v ? tokens.accentDark : tokens.border2 }` } }
						/>
					) ) }
					<Typography sx={ { fontSize: 12.5, color: tokens.muted2 } }>
						{ curDay !== 'all' && curDay
							? sprintf( _n( '%1$d order on %2$s', '%1$d orders on %2$s', filtered.length ), filtered.length, fmtWhenDate( curDay ) )
							: sprintf( _n( '%d order in total', '%d orders in total', filtered.length ), filtered.length ) }
					</Typography>
				</Stack>
			) }

			{ /* Where from? One stream, but any channel is one tap away. */ }
			<Stack direction="row" spacing={ 0.75 } alignItems="center" flexWrap="wrap" useFlexGap sx={ { mb: 2 } }>
				<Chip
					label={ sprintf( __( 'All channels · %d' ), channelCounts.all ) }
					onClick={ () => pickChannel( 'all' ) }
					size="small"
					sx={ { fontWeight: 700, cursor: 'pointer', bgcolor: channel === 'all' ? tokens.ink : tokens.surface, color: channel === 'all' ? '#fff' : tokens.ink2, border: `1px solid ${ channel === 'all' ? tokens.ink : tokens.border2 }` } }
				/>
				{ CHANNELS.map( ( c ) => (
					<Chip
						key={ c.key }
						label={ `${ c.label } · ${ channelCounts[ c.key ] || 0 }` }
						onClick={ () => pickChannel( c.key ) }
						size="small"
						sx={ { fontWeight: 700, cursor: 'pointer', bgcolor: channel === c.key ? c.bg : tokens.surface, color: channel === c.key ? c.fg : tokens.muted, border: `1px solid ${ channel === c.key ? c.fg : tokens.border2 }` } }
					/>
				) ) }
			</Stack>

			{ filtered.length === 0 ? (
				<EmptyState
					icon={ <ReceiptLongIcon /> }
					title={ tab === 'archived' ? __( 'Nothing archived' ) : __( 'No orders here' ) }
					description={ tab === 'archived' ? __( 'Archived orders are kept here as a permanent record.' ) : __( 'Orders placed on your site land here in real time.' ) }
				/>
			) : (
				<Stack spacing={ 3 }>
					{ groups.map( ( g ) => (
						<Box key={ g.label } sx={ g.scheduled ? { p: 1.5, borderRadius: '12px', border: `1px dashed ${ tokens.amber }`, bgcolor: tokens.amberSoft } : {} }>
							<Typography
								onClick={ g.scheduled ? () => setSchedOpen( ( s ) => ( { ...s, [ g.label ]: ! schedExpanded( g ) } ) ) : undefined }
								title={ g.scheduled ? ( schedExpanded( g ) ? __( 'Click to collapse' ) : __( 'Click to expand' ) ) : undefined }
								sx={ { fontSize: 12, fontWeight: 700, textTransform: 'uppercase', letterSpacing: '0.05em', color: g.scheduled ? tokens.amber : tokens.muted2, mb: g.scheduled && ! schedExpanded( g ) ? 0 : 1, display: 'flex', alignItems: 'center', flexWrap: 'wrap', gap: 0.5, ...( g.scheduled ? { cursor: 'pointer', userSelect: 'none', borderRadius: '8px', mx: -0.75, px: 0.75, py: 0.25, transition: 'background .12s ease', '&:hover': { bgcolor: 'rgba(217,119,6,0.12)' } } : {} ) } }
							>
								{ g.scheduled && (
									// The universal "this folds" signal: a chevron that
									// points down when open, right when closed.
									<Box component="span" aria-hidden="true" sx={ { display: 'inline-flex', fontSize: 13, lineHeight: 1, transition: 'transform .15s ease', transform: schedExpanded( g ) ? 'rotate(90deg)' : 'none' } }>
										▶
									</Box>
								) }
								{ g.label } · { g.orders.length }
								{ g.scheduled && (
									<Box component="span" sx={ { textTransform: 'none', letterSpacing: 0, fontWeight: 600 } }>
										{ __( '— pre-orders, not for today’s kitchen' ) }
									</Box>
								) }
								{ g.scheduled && (
									<Box component="span" sx={ { textTransform: 'none', letterSpacing: 0, fontWeight: 700, ml: 'auto', border: `1px solid ${ tokens.amber }`, borderRadius: 999, px: 1, py: 0.1, fontSize: 11 } }>
										{ schedExpanded( g ) ? __( 'Hide ▲' ) : sprintf( __( 'Show %d ▼' ), g.orders.length ) }
									</Box>
								) }
							</Typography>
							{ ( ! g.scheduled || schedExpanded( g ) ) && (
							<Box sx={ { display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(380px, 1fr))', gap: 1.5 } }>
								{ g.orders.map( ( o ) => {
									const m = meta( o.status );
									const pay = PAYMENT[ o.payment ] || null;
									const isNew = o.status === 'new';
									return (
										<Card key={ o.id } hover sx={ { p: 2, ...( isNew ? { borderColor: tokens.accent, boxShadow: `0 0 0 1px ${ tokens.accent }22` } : {} ) } }>
											{ /* Wraps because this row has a ~600px floor once the channel, payment
											     and scheduling chips are on it, and the board is now a multi-column
											     grid — without this the header spills outside its own card. */ }
											<Stack direction="row" alignItems="center" spacing={ 1.5 } flexWrap="wrap" useFlexGap sx={ { mb: 1, rowGap: 1 } }>
												<Typography sx={ { fontWeight: 650, fontSize: 15, fontVariantNumeric: 'tabular-nums' } }>#{ o.number }</Typography>
												<Typography sx={ { fontSize: 13, color: tokens.muted } } noWrap>
													{ o.name }{ o.phone ? ` · ${ o.phone }` : '' } · { o.whenDate ? `${ fmtWhenDate( o.whenDate ) } · ${ o.when }` : ( o.when === 'asap' ? __( 'ASAP' ) : o.when ) }
												</Typography>
												{ ( () => {
													const cm = channelMeta( orderChannel( o ) );
													return cm ? <Chip label={ o.table ? `${ cm.chip } · ${ o.table }` : cm.chip } size="small" sx={ { height: 20, fontSize: 11, fontWeight: 700, color: cm.fg, bgcolor: cm.bg } } /> : null;
												} )() }
												{ !! o.whenDate && (
													<Chip label={ o.whenDate > todayIso() ? __( 'Scheduled' ) : __( 'Pre-ordered' ) } size="small" sx={ { height: 20, fontSize: 11, fontWeight: 700, color: tokens.amber, bgcolor: tokens.amberSoft } } />
												) }
												{ pay && (
													<Chip label={ pay.label } size="small" sx={ { height: 20, fontSize: 11, fontWeight: 600, color: pay.fg, bgcolor: pay.bg } } />
												) }
												{ o.printed && (
													<Chip label={ __( 'Printed' ) } size="small" sx={ { height: 20, fontSize: 11, fontWeight: 600, color: tokens.muted, bgcolor: tokens.soft } } />
												) }
												{ o.fulfilment === 'delivery' && o.channel !== 'dine_in' && (
													<Chip label={ __( 'Delivery' ) } size="small" sx={ { height: 20, fontSize: 11, fontWeight: 700, color: tokens.violet, bgcolor: tokens.violetSoft } } />
												) }
												{ o.channel === 'dine_in' && (
													<Chip label={ o.table ? sprintf( __( 'Dine-in · %s' ), o.table ) : __( 'Dine-in' ) } size="small" sx={ { height: 20, fontSize: 11, fontWeight: 700, color: tokens.accentDark, bgcolor: tokens.accentSoft } } />
												) }
												<Box sx={ { flex: 1 } } />
												<Typography sx={ { fontWeight: 650, fontVariantNumeric: 'tabular-nums', textAlign: 'right' } }>{ money( Number( o.total ) + ( Number( o.taxAdded ) || 0 ) ) }</Typography>
												{ tab !== 'archived' && (
													<Select
														value={ o.status }
														onChange={ ( e ) => setStatus( o.id, e.target.value ) }
														size="small"
														renderValue={ ( v ) => {
															const sm = meta( v );
															return (
																<Stack direction="row" spacing={ 0.75 } alignItems="center" component="span">
																	<Box component="span" sx={ { width: 7, height: 7, borderRadius: '50%', bgcolor: sm.fg, flexShrink: 0 } } />
																	{ sm.label }
																</Stack>
															);
														} }
														sx={ { minWidth: { xs: 104, sm: 130 }, fontWeight: 600, fontSize: 13, color: m.fg, bgcolor: m.bg, borderRadius: '8px', '& fieldset': { border: 'none' } } }
													>
														{ O_STATUS.map( ( s ) => (
															<MenuItem key={ s.key } value={ s.key } sx={ { fontSize: 13, fontWeight: 600 } }>
																<Box component="span" sx={ { width: 7, height: 7, borderRadius: '50%', bgcolor: s.fg, display: 'inline-block', mr: 1, flexShrink: 0 } } />
																{ s.label }
															</MenuItem>
														) ) }
													</Select>
												) }
												<Tooltip title={ __( 'Details' ) }>
													<IconButton size="small" onClick={ () => setDetail( o ) } sx={ { color: tokens.muted } }><InfoOutlinedIcon fontSize="small" /></IconButton>
												</Tooltip>
												<Tooltip title={ __( 'Print ticket' ) }>
													<IconButton size="small" onClick={ () => printTicket( o ) } sx={ { color: tokens.muted } }><PrintIcon fontSize="small" /></IconButton>
												</Tooltip>
												{ tab === 'archived' ? (
													<Tooltip title={ __( 'Restore from archive' ) }>
														<IconButton size="small" onClick={ () => restore( o.id ) } sx={ { color: tokens.muted } }><UnarchiveIcon fontSize="small" /></IconButton>
													</Tooltip>
												) : (
													<Tooltip title={ __( 'Archive (kept on record)' ) }>
														<IconButton size="small" onClick={ () => archive( o.id ) } sx={ { color: tokens.muted2 } }><ArchiveIcon fontSize="small" /></IconButton>
													</Tooltip>
												) }
											</Stack>

											{ isNew && tab !== 'archived' && (
												<Stack direction="row" spacing={ 1 } alignItems="center" flexWrap="wrap" useFlexGap sx={ { mb: 1.25 } }>
													<Button size="small" variant="contained" onClick={ () => accept( o.id ) } sx={ { py: 0.4 } }>{ __( 'Accept' ) }</Button>
													{ ( ! o.when || 'asap' === o.when ) && ! o.whenDate && (
														<Select
															size="small"
															data-dk="order-ready-in"
															value={ String( readyPick[ o.id ] || 0 ) }
															onChange={ ( e ) => setReadyPick( ( p ) => ( { ...p, [ o.id ]: Number( e.target.value ) || 0 } ) ) }
															sx={ { width: 178, fontSize: 12.5 } }
														>
															<MenuItem value="0" sx={ { fontSize: 13 } }>{ ordCfg ? sprintf( __( 'Ready in %d min (usual)' ), 'delivery' === o.fulfilment ? Number( ordCfg.delivery_mins ) || 0 : Number( ordCfg.prep_mins ) || 0 ) : __( 'Ready at the usual time' ) }</MenuItem>
															{ [ 10, 15, 20, 30, 45, 60, 90 ].map( ( m ) => (
																<MenuItem key={ m } value={ String( m ) } sx={ { fontSize: 13 } }>{ sprintf( __( 'Ready in %d min' ), m ) }</MenuItem>
															) ) }
														</Select>
													) }
													{ canVoid && ! ( o.tenders || [] ).length && (
														<Button size="small" variant="outlined" color="error" onClick={ () => reject( o.id ) } sx={ { py: 0.4 } }>{ __( 'Reject' ) }</Button>
													) }
												</Stack>
											) }

											{ ! isNew && tab !== 'archived' && !! o.readyLabel && 'dine_in' !== o.channel && [ 'preparing', 'sent', 'open' ].includes( o.status ) && (
												<Stack direction="row" spacing={ 1 } alignItems="center" sx={ { mb: 1.25 } } data-dk="order-ready-row">
													<Chip size="small" label={ sprintf( __( 'Ready about %s' ), o.readyLabel ) } sx={ { fontWeight: 600, bgcolor: tokens.accentSoft, color: tokens.accentDark } } />
													<Tooltip title={ __( 'Running late? Move the time back 10 minutes. The guest is told by email and on their order page.' ) }>
														<Button size="small" variant="text" onClick={ () => moveReady( o.id, 10 ) } data-dk="order-ready-plus" sx={ { py: 0.2, minWidth: 0 } }>{ __( '+10 min' ) }</Button>
													</Tooltip>
												</Stack>
											) }

											{ ! isNew && tab !== 'archived' && counterOrderDue( o ) && (
												<Button size="small" variant="outlined" onClick={ () => openPayment( o ) } sx={ { py: 0.4, mb: 1.25 } }>{ __( 'Take payment' ) }</Button>
											) }

											<Typography sx={ { fontSize: 12.5, color: tokens.muted, lineHeight: 1.6 } }>
												{ o.items.map( ( li ) => {
													const extra = [ li.priceLabel ]
														.concat( ( li.chosen || [] ).map( ( c ) => c.label ) )
														.concat( ( li.removed || [] ).map( ( r ) => sprintf( __( 'no %s' ), r ) ) )
														.filter( Boolean );
													return `${ li.qty }× ${ li.title }${ extra.length ? ` (${ extra.join( ', ' ) })` : '' }`;
												} ).join( '  ·  ' ) }
											</Typography>
											{ o.fulfilment === 'delivery' && o.address && <Typography sx={ { fontSize: 12.5, color: tokens.violet, mt: 0.5, fontWeight: 600 } }>🛵 { o.address }</Typography> }
											{ o.notes && <Typography sx={ { fontSize: 12.5, color: tokens.ink2, mt: 0.5, fontStyle: 'italic' } }>“{ o.notes }”</Typography> }
										</Card>
									);
								} ) }
							</Box>
							) }
						</Box>
					) ) }
				</Stack>
			) }
			<Drawer anchor="right" open={ !! detail } onClose={ () => setDetail( null ) } disableEnforceFocus sx={ { zIndex: 100000 } }>
				{ detail && <OrderDetail order={ detail } money={ money } onTakePayment={ () => openPayment( detail ) } onClose={ () => setDetail( null ) } onResend={ () => resend( detail.id ) } onCancel={ () => { reject( detail.id ); setDetail( null ); } } onPrint={ ( st ) => printTicket( detail, st ) } onRefund={ ( lines, why ) => { refund( detail.id, lines, why ); setDetail( null ); } } onAmend={ async ( body ) => {
				try {
					const fresh = await api.updateOrder( detail.id, body );
					setDetail( fresh );
					setOrders( ( os ) => os.map( ( o ) => ( o.id === fresh.id ? fresh : o ) ) );
				} catch ( e ) {
					toast.error( e.message || __( 'Could not amend the payment.' ) );
				}
			} } /> }
			</Drawer>
			{ payFor && (
				<BillSheet
					order={ payFor }
					money={ money }
					tableName={ sprintf( __( 'Order #%s' ), payFor.number ) }
					onUpdate={ paymentUpdated }
					onClose={ () => setPayFor( null ) }
					onSettled={ () => setPayFor( null ) }
					servicePct={ servicePct }
					onServicePct={ ( pct ) => { setServicePct( pct ); api.saveOrderSettings( { service_pct: pct } ).catch( () => {} ); } }
				/>
			) }
		</Page>
	);
}

// Staff order builder — phone/walk-in orders. Amount is recomputed server-side.
function NewOrder( { money, onCreated, onCancel } ) {
	// The same tap-to-add menu the till uses — a phone order is taken at POS
	// speed, not through a dropdown. Multi-price dishes render one tile per
	// price so no configurator sheet is ever needed here.
	const [ sections, setSections ] = useState( null );
	const [ sec, setSec ] = useState( 0 ); // 0 = all sections
	const [ lines, setLines ] = useState( [] ); // key = itemId|priceIndex
	const [ name, setName ] = useState( '' );
	const [ phone, setPhone ] = useState( '' );
	const [ notes, setNotes ] = useState( '' );
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( '' );

	useEffect( () => {
		api.getPosMenu()
			.then( ( m ) => setSections( ( m && m.sections ) || [] ) )
			.catch( () => setSections( [] ) );
	}, [] );

	const [ configuring, setConfiguring ] = useState( null ); // item whose options sheet is open

	// One tappable tile per priced variant: "Fish & Chips · Regular £14.50"
	// and "… · Large £17" are separate tiles — the fastest possible pick.
	// A dish with options (extras, required choices, "no onions") gets ONE
	// tile that opens the same options sheet as Take Order, so a phone order
	// carries the same choices and price as the order page.
	const tiles = useMemo( () => {
		const out = [];
		( sections || [] ).forEach( ( s ) => {
			( s.items || [] ).forEach( ( it ) => {
				const prices = it.prices || [];
				if ( ( it.modifiers || [] ).length && prices.length ) {
					out.push( {
						key: it.id + '|opts',
						id: it.id,
						item: it,
						title: it.title,
						label: __( 'options' ),
						unit: Math.min( ...prices.map( ( p ) => priceNumber( p.amount ) ) ),
						from: prices.length > 1,
						off: it.available === false,
						sectionId: s.id,
					} );
					return;
				}
				prices.forEach( ( p, pi ) => {
					out.push( {
						key: it.id + '|' + pi,
						id: it.id,
						priceIndex: pi,
						title: it.title,
						label: p.label || '',
						unit: priceNumber( p.amount ),
						off: it.available === false,
						sectionId: s.id,
					} );
				} );
			} );
		} );
		return out;
	}, [ sections ] );
	const visibleTiles = sec ? tiles.filter( ( t ) => t.sectionId === sec ) : tiles;

	const pushLine = ( line ) => setLines( ( ls ) => {
		const existing = ls.find( ( l ) => l.key === line.key );
		return existing
			? ls.map( ( l ) => ( l.key === line.key ? { ...l, qty: Math.min( 20, l.qty + line.qty ) } : l ) )
			: [ ...ls, line ];
	} );

	const tap = ( t ) => {
		if ( t.off ) {
			return;
		}
		if ( t.item ) {
			setConfiguring( t.item );
			return;
		}
		pushLine( { key: t.key, id: t.id, priceIndex: t.priceIndex, choices: {}, removed: {}, title: t.title + ( t.label ? ` (${ t.label })` : '' ), unit: t.unit, qty: 1 } );
	};

	// The options sheet hands back { itemId, qty, priceIndex, choices, removed };
	// show the staff member the same price and wording the server will compute.
	const addConfigured = ( it, sel ) => {
		const groups = it.modifiers || [];
		const variant = ( it.prices || [] )[ sel.priceIndex ] || ( it.prices || [] )[ 0 ] || {};
		let unit = priceNumber( variant.amount );
		const bits = [];
		groups.forEach( ( g, gi ) => {
			( ( 'remove' === g.type ? sel.removed : sel.choices )[ gi ] || [] ).forEach( ( oi ) => {
				const opt = ( g.options || [] )[ oi ];
				if ( ! opt ) {
					return;
				}
				if ( 'remove' === g.type ) {
					bits.push( sprintf( __( 'No %s' ), opt.label ) );
				} else {
					unit += priceNumber( opt.price );
					bits.push( opt.label );
				}
			} );
		} );
		const label = [ ( it.prices || [] ).length > 1 ? variant.label : '', ...bits ].filter( Boolean ).join( ', ' );
		pushLine( {
			key: [ it.id, sel.priceIndex, JSON.stringify( sel.choices ), JSON.stringify( sel.removed ) ].join( '|' ),
			id: it.id,
			priceIndex: sel.priceIndex,
			choices: sel.choices,
			removed: sel.removed,
			title: it.title + ( label ? ` (${ label })` : '' ),
			unit,
			qty: sel.qty,
		} );
		setConfiguring( null );
	};
	const setQty = ( key, d ) => setLines( ( ls ) => ls.map( ( l ) => ( l.key === key ? { ...l, qty: Math.max( 1, l.qty + d ) } : l ) ).filter( ( l ) => l.qty > 0 ) );
	const removeLine = ( key ) => setLines( ( ls ) => ls.filter( ( l ) => l.key !== key ) );
	const total = lines.reduce( ( s, l ) => s + l.unit * l.qty, 0 );

	const create = async () => {
		if ( ! lines.length ) {
			setError( __( 'Add at least one item.' ) );
			return;
		}
		setSaving( true );
		setError( '' );
		try {
			const order = await api.createOrder( {
				items: lines.map( ( l ) => ( { itemId: l.id, qty: l.qty, priceIndex: l.priceIndex, choices: l.choices, removed: l.removed } ) ),
				name,
				phone,
				notes,
				when: 'asap',
				payment: 'unpaid',
			} );
			onCreated( order );
		} catch ( e ) {
			setError( e.message || __( 'Could not create the order.' ) );
		} finally {
			setSaving( false );
		}
	};

	return (
		<Box sx={ { p: { xs: 2, md: 3 }, maxHeight: '90vh', overflowY: 'auto' } }>
			<Typography variant="subtitle2" sx={ { color: tokens.ink, mb: 1.5, fontSize: 16, fontWeight: 700 } }>{ __( 'New order (phone / walk-in)' ) }</Typography>
			<Stack direction={ { xs: 'column', md: 'row' } } spacing={ 2.5 } alignItems="flex-start">
				{ /* Left: the tap-to-add menu, straight from the till. */ }
				<Box sx={ { flex: 1, minWidth: 0, width: '100%' } }>
					{ sections === null ? (
						<Stack direction="row" spacing={ 1 } alignItems="center" sx={ { color: tokens.muted, py: 3 } }>
							<CircularProgress size={ 16 } />
							<Typography sx={ { fontSize: 13 } }>{ __( 'Loading the menu…' ) }</Typography>
						</Stack>
					) : tiles.length === 0 ? (
						<Typography sx={ { fontSize: 13, color: tokens.muted, py: 3 } }>{ __( 'No priced dishes yet — add prices in the Menu Builder first.' ) }</Typography>
					) : (
						<>
							<Stack direction="row" spacing={ 0.75 } flexWrap="wrap" useFlexGap sx={ { mb: 1.25 } }>
								<Chip label={ __( 'All' ) } size="small" onClick={ () => setSec( 0 ) } sx={ { fontWeight: 700, cursor: 'pointer', bgcolor: sec === 0 ? tokens.accentSoft : tokens.surface, color: sec === 0 ? tokens.accentDark : tokens.muted, border: `1px solid ${ sec === 0 ? tokens.accentDark : tokens.border2 }` } } />
								{ ( sections || [] ).filter( ( s ) => ( s.items || [] ).length ).map( ( s ) => (
									<Chip key={ s.id } label={ s.name } size="small" onClick={ () => setSec( s.id ) } sx={ { fontWeight: 700, cursor: 'pointer', bgcolor: sec === s.id ? tokens.accentSoft : tokens.surface, color: sec === s.id ? tokens.accentDark : tokens.muted, border: `1px solid ${ sec === s.id ? tokens.accentDark : tokens.border2 }` } } />
								) ) }
							</Stack>
							<Box sx={ { display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(150px, 1fr))', gap: 1 } }>
								{ visibleTiles.map( ( t ) => (
									<Box
										key={ t.key }
										component="button"
										type="button"
										onClick={ () => tap( t ) }
										disabled={ t.off }
										sx={ {
											textAlign: 'left', fontFamily: 'inherit', cursor: t.off ? 'not-allowed' : 'pointer',
											border: `1px solid ${ tokens.border }`, borderRadius: '10px', bgcolor: t.off ? tokens.soft : tokens.surface,
											px: 1.25, py: 1, opacity: t.off ? 0.55 : 1, transition: 'border-color .12s, box-shadow .12s',
											'&:hover': t.off ? {} : { borderColor: tokens.accent, boxShadow: tokens.shadowSm },
										} }
									>
										<Typography sx={ { fontSize: 13, fontWeight: 650, color: tokens.ink, lineHeight: 1.25 } }>
											{ t.title }{ t.label ? <Box component="span" sx={ { color: tokens.muted, fontWeight: 600 } }> · { t.label }</Box> : null }
										</Typography>
										<Typography sx={ { fontSize: 12.5, fontWeight: 700, color: t.off ? tokens.muted2 : tokens.accentDark, mt: 0.25 } }>
											{ t.off ? __( '86’d' ) : ( t.from ? sprintf( __( 'from %s' ), money( t.unit ) ) : money( t.unit ) ) }
										</Typography>
									</Box>
								) ) }
							</Box>
						</>
					) }
				</Box>

				{ /* Right: the order so far + customer details. */ }
				<Box sx={ { width: { xs: '100%', md: 340 }, flexShrink: 0 } }>
					<Typography sx={ { fontSize: 12, fontWeight: 700, textTransform: 'uppercase', letterSpacing: '0.05em', color: tokens.muted2, mb: 0.75 } }>
						{ __( 'The order' ) }
					</Typography>
					{ lines.length === 0 ? (
						<Typography sx={ { fontSize: 13, color: tokens.muted, mb: 1.5 } }>{ __( 'Tap dishes to add them.' ) }</Typography>
					) : (
						<Stack spacing={ 0.75 } sx={ { mb: 1.5 } }>
							{ lines.map( ( l ) => (
								<Stack key={ l.key } direction="row" alignItems="center" spacing={ 0.75 } sx={ { bgcolor: tokens.soft, borderRadius: 2, px: 1.25, py: 0.6 } }>
									<Typography sx={ { flex: 1, fontSize: 13, minWidth: 0, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' } }>{ l.title }</Typography>
									<IconButton size="small" onClick={ () => setQty( l.key, -1 ) }>−</IconButton>
									<Typography sx={ { width: 22, textAlign: 'center', fontWeight: 700, fontSize: 13 } }>{ l.qty }</Typography>
									<IconButton size="small" onClick={ () => setQty( l.key, 1 ) }>+</IconButton>
									<Typography sx={ { width: 62, textAlign: 'right', fontWeight: 650, fontSize: 13 } }>{ money( l.unit * l.qty ) }</Typography>
									<IconButton size="small" onClick={ () => removeLine( l.key ) } sx={ { color: tokens.muted2 } }><DeleteOutlineIcon fontSize="small" /></IconButton>
								</Stack>
							) ) }
						</Stack>
					) }
					<Stack spacing={ 1.25 }>
						<TextField size="small" label={ __( 'Customer name' ) } value={ name } onChange={ ( e ) => setName( e.target.value ) } fullWidth />
						<TextField size="small" label={ __( 'Phone' ) } value={ phone } onChange={ ( e ) => setPhone( e.target.value ) } fullWidth />
						<TextField size="small" fullWidth label={ __( 'Notes (allergies, requests…)' ) } value={ notes } onChange={ ( e ) => setNotes( e.target.value ) } />
					</Stack>
					{ error && <Typography sx={ { color: tokens.red, fontSize: 13, mt: 1 } }>{ error }</Typography> }
					<Stack direction="row" alignItems="center" spacing={ 1.5 } sx={ { mt: 1.5 } }>
						<Typography sx={ { fontWeight: 800, fontSize: 17 } }>{ money( total ) }</Typography>
						<Box sx={ { flex: 1 } } />
						<Button onClick={ onCancel } sx={ { color: tokens.muted } }>{ __( 'Cancel' ) }</Button>
						<Button variant="contained" onClick={ create } disabled={ saving || lines.length === 0 }>
							{ saving ? __( 'Creating…' ) : __( 'Create order' ) }
						</Button>
					</Stack>
				</Box>
			</Stack>
			{ configuring && (
				<ModifierSheet
					item={ configuring }
					money={ money }
					onAdd={ ( sel ) => addConfigured( configuring, sel ) }
					onClose={ () => setConfiguring( null ) }
				/>
			) }
		</Box>
	);
}

// Settings-row furniture: every setting gets a name + a plain-English line on
// the left and its control on the right — first-time readable, never mushed.
function SGroup( { title, children } ) {
	return (
		<Box sx={ { mb: 2 } }>
			<Typography sx={ { fontSize: 11.5, fontWeight: 700, letterSpacing: '0.06em', textTransform: 'uppercase', color: tokens.muted2, mb: 0.5 } }>{ title }</Typography>
			<Box sx={ { border: `1px solid ${ tokens.border }`, borderRadius: '12px', px: 2, py: 0.5 } }>{ children }</Box>
		</Box>
	);
}
function SRow( { title, desc, children, last } ) {
	return (
		<Stack data-setting={ title } direction={ { xs: 'column', sm: 'row' } } alignItems={ { xs: 'flex-start', sm: 'center' } } spacing={ 1.5 } sx={ { py: 1.4, borderBottom: last ? 'none' : `1px solid ${ tokens.soft }` } } // wording-ignore
		>
			<Box sx={ { flex: 1, minWidth: 0, pr: 1 } }>
				<Typography sx={ { fontSize: 13.5, fontWeight: 650, color: tokens.ink } }>{ title }</Typography>
				<Typography sx={ { fontSize: 12.5, color: tokens.muted, mt: 0.2, lineHeight: 1.5 } }>{ desc }</Typography>
			</Box>
			<Box sx={ { flexShrink: 0 } }>{ children }</Box>
		</Stack>
	);
}

// Delivery zones by postcode: each zone has its own fee and minimum. With no
// zones, every delivery pays the flat fee above. With zones, the checkout asks
// for the postcode and only delivers to postcodes that start with one of them.
function DeliveryZones( { zones, onChange } ) {
	const set = ( i, change ) => onChange( zones.map( ( z, k ) => ( k === i ? { ...z, ...change } : z ) ) );
	return (
		<Box sx={ { py: 1.5 } } data-dk="delivery-zones">
			<Typography sx={ { fontSize: 14, fontWeight: 600, color: tokens.ink } }>{ __( 'Delivery zones by postcode' ) }</Typography>
			<Typography sx={ { fontSize: 12.5, color: tokens.muted, mb: 1 } }>
				{ __( 'Optional. Charge a different fee for nearer and further postcodes. For each zone, type how its postcodes start, for example GL50, GL51. The checkout then asks for the postcode, shows the right fee, and tells anyone outside your zones that you do not deliver there. With no zones, everyone pays the delivery fee above.' ) }
			</Typography>
			{ zones.map( ( z, i ) => (
				<Stack key={ i } direction={ { xs: 'column', md: 'row' } } spacing={ 1 } alignItems={ { md: 'flex-start' } } sx={ { py: 0.75 } } data-dk="delivery-zone">
					<TextField size="small" label={ __( 'Zone name' ) } placeholder={ __( 'Town centre' ) } value={ z.name || '' } onChange={ ( e ) => set( i, { name: e.target.value } ) } sx={ { width: 170 } } inputProps={ { maxLength: 60, 'data-dk': 'zone-name' } } />
					<TextField size="small" label={ __( 'Postcodes start with' ) } placeholder={ __( 'GL50, GL51' ) } value={ Array.isArray( z.codes ) ? z.codes.join( ', ' ) : ( z.codes || '' ) } onChange={ ( e ) => set( i, { codes: e.target.value } ) } sx={ { flex: 1, minWidth: 200 } } inputProps={ { 'data-dk': 'zone-codes' } } />
					<TextField size="small" type="number" label={ __( 'Fee' ) } value={ z.fee != null ? z.fee : 0 } onChange={ ( e ) => set( i, { fee: Math.max( 0, parseFloat( e.target.value ) || 0 ) } ) } sx={ { width: 100 } } inputProps={ { min: 0, step: 0.5, 'data-dk': 'zone-fee' } } />
					<TextField size="small" type="number" label={ __( 'Minimum order' ) } value={ z.min != null ? z.min : 0 } onChange={ ( e ) => set( i, { min: Math.max( 0, parseFloat( e.target.value ) || 0 ) } ) } sx={ { width: 130 } } inputProps={ { min: 0, step: 1, 'data-dk': 'zone-min' } } />
					<Tooltip title={ __( 'Remove this zone' ) }>
						<IconButton size="small" aria-label={ __( 'Remove this zone' ) } onClick={ () => onChange( zones.filter( ( _, k ) => k !== i ) ) } sx={ { color: tokens.muted, mt: { md: 0.5 } } }>
							<DeleteOutlineIcon fontSize="small" />
						</IconButton>
					</Tooltip>
				</Stack>
			) ) }
			{ zones.length < 20 && (
				<Button size="small" variant="outlined" startIcon={ <AddIcon /> } onClick={ () => onChange( [ ...zones, { id: '', name: '', codes: '', fee: 0, min: 0 } ] ) } sx={ { mt: 0.5 } } data-dk="zone-add">
					{ __( 'Add a zone' ) }
				</Button>
			) }
			<Typography sx={ { fontSize: 12, color: tokens.muted2, mt: 1 } }>
				{ __( 'A zone needs a name and at least one postcode start to be used. When a postcode fits two zones, the longer match wins (GL50 2 beats GL50).' ) }
			</Typography>
		</Box>
	);
}

function OrderSettings() {
	const [ cfg, setCfg ] = useState( null );
	const [ saveState, setSaveState ] = useState( 'idle' );
	const [ copied, setCopied ] = useState( false );
	const debounce = useRef( null );
	const pageChanged = useRef( false );

	useEffect( () => {
		api.getOrderSettings().then( setCfg );
	}, [] );

	const patch = ( p ) => {
		if ( 'online_page' in p ) {
			pageChanged.current = true;
		}
		const next = { ...cfg, ...p };
		setCfg( next );
		clearTimeout( debounce.current );
		setSaveState( 'saving' );
		debounce.current = setTimeout( () => {
			api.saveOrderSettings( next ).then( () => {
				setSaveState( 'saved' );
				if ( pageChanged.current ) {
					pageChanged.current = false;
					window.dispatchEvent( new Event( 'dinekit:order-page' ) );
				}
			} ).catch( () => setSaveState( 'error' ) );
		}, 500 );
	};

	if ( ! cfg ) {
		return <Box sx={ { display: 'flex', justifyContent: 'center', py: 3 } }><CircularProgress size={ 22 } /></Box>;
	}

	const copyShortcode = () => {
		copyToClipboard( '[dinekit_order]' ).then( () => setCopied( true ) );
	};

	const orderPages = ( cfg.choices && cfg.choices.pages ) || [];
	const menus = ( cfg.choices && cfg.choices.menus ) || [];
	// A saved page that no longer has the order form shows as Automatic, which
	// is also what the server falls back to.
	const pickValue = ( id ) => ( orderPages.some( ( p ) => p.id === Number( id ) ) ? Number( id ) : 0 );
	const pageLabel = ( p ) => ( p.title || __( '(no title)' ) ) + ' · ' + ( p.url || '' ).replace( /^https?:\/\/[^/]+/, '' ) + ( 'draft' === p.status ? ' ' + __( '(draft)' ) : '' );

	return (
		<Box sx={ { bgcolor: tokens.surface, border: `1px solid ${ tokens.border }`, borderRadius: 3, p: 2.5, mb: 2 } }>
			<Stack direction="row" alignItems="center" justifyContent="space-between" sx={ { mb: 2 } }>
				<Typography variant="subtitle2" sx={ { color: tokens.ink } }>{ __( 'Ordering settings' ) }</Typography>
				{ /* Save feedback lives in the topbar pill only (no duplicates). */ }
			</Stack>

			<SGroup title={ __( 'Taking orders' ) }>
				<SRow title={ __( 'Accept online orders' ) } desc={ __( 'Collection and delivery orders from your ordering page. Off = the menu still shows online, but checkout is closed. Table QR orders have their own switch below.' ) }>
					<Switch checked={ cfg.enabled } onChange={ ( e ) => patch( { enabled: e.target.checked } ) } data-dk="orders-enabled" />
				</SRow>
				<SRow title={ __( 'Accept table QR orders' ) } desc={ __( 'Guests at a table scan its QR code and order from their phone. Off = scanning a table code shows a message asking them to order from staff.' ) }>
					<Switch checked={ cfg.table_enabled !== false } onChange={ ( e ) => patch( { table_enabled: e.target.checked } ) } data-dk="table-enabled" />
				</SRow>
				<SRow title={ __( 'Auto-accept orders' ) } desc={ __( 'On: new orders go straight to the kitchen. Off (recommended with card payments): every order waits for your Accept — a held card is only charged when you accept.' ) }>
					<Switch checked={ !! cfg.auto_accept } onChange={ ( e ) => patch( { auto_accept: e.target.checked } ) } />
				</SRow>
				<SRow title={ __( 'When you\'re closed' ) } desc={ __( 'Outside your opening hours, diners can still browse the menu. Choose whether they can also order for later today. Those orders always wait for your Accept.' ) }>
					<Select size="small" value={ 'later' === cfg.closed_orders ? 'later' : 'none' } onChange={ ( e ) => patch( { closed_orders: e.target.value } ) } sx={ { width: 240, fontSize: 13 } }>
						<MenuItem value="none" sx={ { fontSize: 13 } }>{ __( 'No orders until we open' ) }</MenuItem>
						<MenuItem value="later" sx={ { fontSize: 13 } }>{ __( 'Take orders for later today' ) }</MenuItem>
					</Select>
				</SRow>
				<SRow title={ __( 'Order page layout' ) } desc={ __( 'How your dishes are shown to guests on the order page. List: one dish per row with a small photo. Picture grid: large photos side by side, good for menus with many dishes.' ) }>
					<Select size="small" data-dk="order-layout" value={ 'grid' === cfg.order_layout ? 'grid' : 'list' } onChange={ ( e ) => patch( { order_layout: e.target.value } ) } sx={ { width: 240, fontSize: 13 } }>
						<MenuItem value="list" sx={ { fontSize: 13 } }>{ __( 'List' ) }</MenuItem>
						<MenuItem value="grid" sx={ { fontSize: 13 } }>{ __( 'Picture grid' ) }</MenuItem>
					</Select>
				</SRow>
				<SRow title={ __( 'Table QR: pay upfront' ) } desc={ __( 'Off: an order from a table\'s QR code joins that table\'s tab, paid at the end like normal dining. On: guests pay by card as they order, each time.' ) } last>
					<Switch checked={ !! cfg.table_qr_pay } onChange={ ( e ) => patch( { table_qr_pay: e.target.checked } ) } />
				</SRow>
			</SGroup>

			{ ( orderPages.length > 1 || menus.length > 1 ) && (
				<SGroup title={ __( 'Pages and menus' ) }>
					{ orderPages.length > 1 && (
						<>
							<SRow title={ __( 'Online ordering page' ) } desc={ __( 'The page you share with customers for takeaway and collection. Used for the link at the top of Orders, its Copy, Preview and QR code, and the Order online button on your menu.' ) }>
								<Select size="small" value={ pickValue( cfg.online_page ) } onChange={ ( e ) => patch( { online_page: Number( e.target.value ) } ) } sx={ { width: 240, fontSize: 13 } } data-dk="online-page">
									<MenuItem value={ 0 } sx={ { fontSize: 13 } }>{ __( 'Automatic (oldest order page)' ) }</MenuItem>
									{ orderPages.map( ( p ) => <MenuItem key={ p.id } value={ p.id } sx={ { fontSize: 13 } }>{ pageLabel( p ) }</MenuItem> ) }
								</Select>
							</SRow>
							<SRow title={ __( 'Table QR ordering page' ) } desc={ __( 'The page a table\'s QR code opens. Changing it only affects QR codes you print from now on. Cards already on your tables keep working. When it is a different page from your online ordering page, it only takes table orders: opened without scanning a table code, it asks the guest to scan one.' ) } last={ menus.length < 2 }>
								<Select size="small" value={ pickValue( cfg.table_page ) } onChange={ ( e ) => patch( { table_page: Number( e.target.value ) } ) } sx={ { width: 240, fontSize: 13 } } data-dk="table-page">
									<MenuItem value={ 0 } sx={ { fontSize: 13 } }>{ __( 'Automatic (oldest order page)' ) }</MenuItem>
									{ orderPages.map( ( p ) => <MenuItem key={ p.id } value={ p.id } sx={ { fontSize: 13 } }>{ pageLabel( p ) }</MenuItem> ) }
								</Select>
							</SRow>
						</>
					) }
					{ menus.length > 1 && (
						<SRow title={ __( 'Menu for Take Order' ) } desc={ __( 'The dishes staff see in Take Order and in New order. Pick your dine-in menu if your online menu is different.' ) } last>
							<Select size="small" value={ menus.some( ( m ) => m.id === Number( cfg.pos_menu ) ) ? Number( cfg.pos_menu ) : 0 } onChange={ ( e ) => patch( { pos_menu: Number( e.target.value ) } ) } sx={ { width: 240, fontSize: 13 } } data-dk="pos-menu">
								<MenuItem value={ 0 } sx={ { fontSize: 13 } }>{ __( 'All menus' ) }</MenuItem>
								{ menus.map( ( m ) => <MenuItem key={ m.id } value={ m.id } sx={ { fontSize: 13 } }>{ m.name }</MenuItem> ) }
							</Select>
						</SRow>
					) }
				</SGroup>
			) }

			<SGroup title={ __( 'Timing & capacity' ) }>
				<SRow title={ __( 'Prep time (minutes)' ) } desc={ __( 'How long the kitchen needs. An “ASAP” order is promised in about this long, and it\'s the earliest collection time diners are offered.' ) }>
					<TextField type="number" size="small" value={ cfg.prep_mins } onChange={ ( e ) => patch( { prep_mins: Math.max( 0, parseInt( e.target.value, 10 ) || 0 ) } ) } sx={ { width: 110 } } />
				</SRow>
				<SRow title={ __( 'Slot length (minutes)' ) } desc={ __( 'Orders are counted in time slots of this length — the window the capacity cap below applies to.' ) }>
					<TextField type="number" size="small" value={ cfg.slot_mins != null ? cfg.slot_mins : 15 } onChange={ ( e ) => patch( { slot_mins: Math.max( 5, parseInt( e.target.value, 10 ) || 15 ) } ) } sx={ { width: 110 } } />
				</SRow>
				<SRow title={ __( 'Max orders per slot' ) } desc={ __( 'Cap how many online orders can target the same slot, so a rush can\'t swamp the kitchen. Full slots grey out in the diner\'s time picker. 0 = no limit.' ) }>
					<TextField type="number" size="small" value={ cfg.slot_max != null ? cfg.slot_max : 0 } onChange={ ( e ) => patch( { slot_max: Math.max( 0, parseInt( e.target.value, 10 ) || 0 ) } ) } sx={ { width: 110 } } />
				</SRow>
				<SRow title={ __( 'Pre-order days ahead' ) } desc={ __( 'Let diners order for later days — tomorrow\'s lunch, Saturday\'s collection. They\'re only offered times you\'re open, and scheduled orders always arrive held for your Accept. 0 = today only.' ) }>
					<TextField type="number" size="small" value={ cfg.preorder_days != null ? cfg.preorder_days : 0 } onChange={ ( e ) => patch( { preorder_days: Math.max( 0, Math.min( 14, parseInt( e.target.value, 10 ) || 0 ) ) } ) } sx={ { width: 110 } } />
				</SRow>
				<SRow title={ __( 'Kitchen sees timed orders (minutes before)' ) } desc={ __( 'A “collect at 19:00” order joins the Kitchen Display this many minutes before its slot, instead of sitting on the screen all day. 0 = show all day.' ) } last>
					<TextField type="number" size="small" value={ cfg.kds_lead_mins != null ? cfg.kds_lead_mins : 60 } onChange={ ( e ) => patch( { kds_lead_mins: Math.max( 0, Math.min( 1440, parseInt( e.target.value, 10 ) || 0 ) ) } ) } sx={ { width: 110 } } />
				</SRow>
			</SGroup>

			<SGroup title={ __( 'Money' ) }>
				<SRow title={ __( 'Minimum order' ) } desc={ __( 'The smallest basket the checkout accepts. 0 = no minimum.' ) }>
					<TextField type="number" size="small" value={ cfg.min_order } onChange={ ( e ) => patch( { min_order: Math.max( 0, parseFloat( e.target.value ) || 0 ) } ) } sx={ { width: 110 } } />
				</SRow>
				<SRow title={ __( 'Let guests pay when they collect' ) } desc={ __( 'Only matters when card payments are on. Off: every online order is paid by card. On: guests ordering for collection choose between paying by card now and paying when they collect. Delivery and table orders are not affected.' ) }>
					<Switch checked={ !! cfg.pay_later } onChange={ ( e ) => patch( { pay_later: e.target.checked } ) }data-dk="order-pay-later" />
				</SRow>
				<SRow title={ __( 'Cancel unpaid card orders after' ) } desc={ __( 'An online order waiting for its card payment stays off your screens and sends no alerts. If it is not paid in this time, it is cancelled on its own.' ) }>
					<Select size="small" data-dk="order-unpaid-mins" value={ String( Number( cfg.unpaid_mins ) || 30 ) } onChange={ ( e ) => patch( { unpaid_mins: Number( e.target.value ) || 30 } ) } sx={ { width: 200, fontSize: 13 } }>
						{ [ 15, 30, 60, 120, 240 ].map( ( m ) => (
							<MenuItem key={ m } value={ String( m ) } sx={ { fontSize: 13 } }>{ m < 60 ? sprintf( __( '%d minutes' ), m ) : sprintf( _n( '%d hour', '%d hours', m / 60 ), m / 60 ) }</MenuItem>
						) ) }
					</Select>
				</SRow>
				<SRow title={ __( 'Ask for a tip when guests pay online' ) } desc={ __( 'Only matters when card payments are on. Guests paying by card at the online checkout, and on the Pay by QR page, can add a tip of 5%, 10% or 12.5%, or their own amount. No tip is chosen for them. Tips show in Reports with the tips from the till.' ) }>
					<Switch checked={ !! cfg.online_tips } onChange={ ( e ) => patch( { online_tips: e.target.checked } ) } data-dk="order-online-tips" />
				</SRow>
				<SRow title={ __( 'Take vouchers at the till' ) } desc={ __( 'Shows a Voucher button when taking payment, which asks staff to confirm the amount first. Off: no Voucher button, and a payment cannot be recorded or changed to a voucher.' ) }>
					<Switch checked={ false !== cfg.vouchers } onChange={ ( e ) => patch( { vouchers: e.target.checked } ) } data-dk="order-vouchers" />
				</SRow>
				<SRow title={ __( 'Round cash payments' ) } desc={ __( 'For countries where small coins are not used. Each cash payment at the till is rounded to the nearest step, for example 99.70 becomes 100.00. Card and online payments are always the exact amount.' ) } last>
					<Select size="small" data-dk="order-cash-rounding" value={ String( Number( cfg.cash_rounding ) || 0 ) } onChange={ ( e ) => patch( { cash_rounding: Number( e.target.value ) || 0 } ) } sx={ { width: 200, fontSize: 13 } }>
						<MenuItem value="0" sx={ { fontSize: 13 } }>{ __( 'No rounding' ) }</MenuItem>
						{ [ 0.05, 0.1, 0.5, 1, 5, 10 ].map( ( s ) => (
							<MenuItem key={ s } value={ String( s ) } sx={ { fontSize: 13 } }>{ sprintf( __( 'To the nearest %s' ), s < 1 ? s.toFixed( 2 ) : String( s ) ) }</MenuItem>
						) ) }
					</Select>
				</SRow>
			</SGroup>

			<SGroup title={ __( 'Loyalty points' ) }>
				<SRow title={ __( 'Points for every 1 spent' ) } desc={ __( 'How many points a member earns for each 1 of your currency on a paid bill. 1 means a bill of 25.00 earns 25 points. 0 = no points are earned.' ) }>
					<TextField type="number" size="small" value={ cfg.loyalty_earn != null ? cfg.loyalty_earn : 1 } onChange={ ( e ) => patch( { loyalty_earn: Math.max( 0, Math.min( 100, parseFloat( e.target.value ) || 0 ) ) } ) } sx={ { width: 110 } } inputProps={ { min: 0, step: 0.5, 'data-dk': 'loyalty-earn' } } />
				</SRow>
				<SRow title={ __( 'Points worth 1 off' ) } desc={ __( 'How many points take 1 of your currency off a bill when a member redeems them. 20 means 100 points are worth 5.00. Changing this changes what points already collected are worth.' ) }>
					<TextField type="number" size="small" value={ cfg.loyalty_redeem != null ? cfg.loyalty_redeem : 20 } onChange={ ( e ) => patch( { loyalty_redeem: Math.max( 1, parseInt( e.target.value, 10 ) || 1 ) } ) } sx={ { width: 110 } } inputProps={ { min: 1, step: 1, 'data-dk': 'loyalty-redeem' } } />
				</SRow>
				<SRow title={ __( 'Points on online orders' ) } desc={ __( 'Adds a tick-box to your online checkout: “Collect loyalty points with this order”. A guest who ticks it becomes a member (matched by their email or phone) and gets their points once the order is paid. Members and their points are found in Take Order, on the bill, under Loyalty.' ) }>
					<Switch checked={ !! cfg.loyalty_online } onChange={ ( e ) => patch( { loyalty_online: e.target.checked } ) }data-dk="loyalty-online" />
				</SRow>
				<SRow title={ __( 'Spend points on online orders' ) } desc={ __( 'Members can use their points at the online checkout. To keep points safe, the guest asks for a code, which is emailed to the address on their membership, and types it in. The points are taken off when the order is placed and given back if it is cancelled. Not for table orders.' ) } last>
					<Switch checked={ !! cfg.loyalty_spend } onChange={ ( e ) => patch( { loyalty_spend: e.target.checked } ) } data-dk="loyalty-spend-online" />
				</SRow>
			</SGroup>

			<SGroup title={ __( 'Notifications & printing' ) }>
				<SRow title={ __( 'Email notifications' ) } desc={ __( 'Email the customer their confirmation and receipt, and alert the kitchen about each new order.' ) }>
					<Switch checked={ cfg.emails_enabled } onChange={ ( e ) => patch( { emails_enabled: e.target.checked } ) } />
				</SRow>
				<SRow title={ __( 'Email the guest when their order is ready' ) } desc={ __( 'When you mark a collection order Ready, the guest gets a “ready to collect” email. Every online order also has its own page where the guest can follow it; the link is in their emails.' ) }>
					<Switch checked={ !! cfg.ready_email } onChange={ ( e ) => patch( { ready_email: e.target.checked } ) } data-dk="order-ready-email" />
				</SRow>
				<SRow title={ __( 'Kitchen email' ) } desc={ __( 'Where new-order alerts are sent. Leave blank to use the site admin address.' ) }>
					<TextField type="email" size="small" placeholder={ __( 'Defaults to site admin' ) } value={ cfg.notify_email } onChange={ ( e ) => patch( { notify_email: e.target.value } ) } sx={ { width: 240 } } />
				</SRow>
				<SRow
					title={ __( 'Kitchen printer email' ) }
					desc={ tx(
						__( 'Auto-print tickets on a thermal printer that has its own email address (e.g. %1$s via Epson Connect, %2$s via CloudPRNT) — when an order is accepted, DineKit emails it a plain ticket and it prints itself, no computer needed. Leave blank to print manually from the order card.' ),
						<strong>Epson TM-m30</strong>, // wording-ignore
						<strong>Star mC-Print</strong> // wording-ignore
					) }
					last
				>
					<TextField type="email" size="small" placeholder="abc123@print.epsonconnect.com" value={ cfg.printer_email || '' } onChange={ ( e ) => patch( { printer_email: e.target.value } ) } sx={ { width: 260 } } // wording-ignore
					/>
				</SRow>
			</SGroup>

			<SGroup title={ __( 'Delivery' ) }>
				<SRow title={ __( 'Offer delivery' ) } desc={ __( 'Diners choose collection or delivery at checkout. (No live driver tracking yet.)' ) } last={ ! cfg.delivery_enabled }>
					<Switch checked={ !! cfg.delivery_enabled } onChange={ ( e ) => patch( { delivery_enabled: e.target.checked } ) } />
				</SRow>
				{ cfg.delivery_enabled && (
					<>
						<SRow title={ __( 'Delivery fee' ) } desc={ __( 'Flat fee added to every delivery order.' ) }>
							<TextField type="number" size="small" value={ cfg.delivery_fee } onChange={ ( e ) => patch( { delivery_fee: Math.max( 0, parseFloat( e.target.value ) || 0 ) } ) } sx={ { width: 110 } } />
						</SRow>
						<SRow title={ __( 'Delivery minimum' ) } desc={ __( 'The smallest food total you\'ll deliver for. 0 = none.' ) }>
							<TextField type="number" size="small" value={ cfg.delivery_min } onChange={ ( e ) => patch( { delivery_min: Math.max( 0, parseFloat( e.target.value ) || 0 ) } ) } sx={ { width: 110 } } />
						</SRow>
						<SRow title={ __( 'Delivery time (minutes)' ) } desc={ __( 'The estimate shown to diners at checkout.' ) }>
							<TextField type="number" size="small" value={ cfg.delivery_mins } onChange={ ( e ) => patch( { delivery_mins: Math.max( 0, parseInt( e.target.value, 10 ) || 0 ) } ) } sx={ { width: 110 } } />
						</SRow>
						<SRow title={ __( 'Delivery area' ) } desc={ __( 'A note shown at checkout so diners know if you\'ll reach them — e.g. “within 3 miles of GL1”.' ) }>
							<TextField size="small" placeholder={ __( 'e.g. within 3 miles' ) } value={ cfg.delivery_area } onChange={ ( e ) => patch( { delivery_area: e.target.value } ) } sx={ { width: 240 } } />
						</SRow>
						<DeliveryZones zones={ cfg.delivery_zones || [] } onChange={ ( z ) => patch( { delivery_zones: z } ) } />
					</>
				) }
			</SGroup>

			<Divider sx={ { my: 2 } } />
			<Stack direction="row" alignItems="center" spacing={ 1.5 } flexWrap="wrap" useFlexGap>
				<Typography sx={ { fontSize: 13, color: tokens.muted } }>
					{ __( 'Add the ordering page anywhere with this shortcode:' ) }
				</Typography>
				<Chip
					label="[dinekit_order]" // wording-ignore
					onClick={ copyShortcode }
					onDelete={ copyShortcode }
					deleteIcon={ <ContentCopyIcon /> }
					sx={ { fontFamily: 'monospace', fontWeight: 600, bgcolor: tokens.soft } }
				/>
			</Stack>
			<Typography sx={ { fontSize: 12, color: tokens.muted2, mt: 1.5 } }>
				{ __( 'Card payment runs on your own Stripe (0% commission) — connect it in Integrations. With auto-accept off, a customer\'s card is held and only charged when you accept.' ) }
			</Typography>
			<Snackbar open={ copied } autoHideDuration={ 1800 } onClose={ () => setCopied( false ) } message={ __( 'Shortcode copied' ) } anchorOrigin={ { vertical: 'bottom', horizontal: 'center' } } />
		</Box>
	);
}

function DSection( { title, action, children } ) {
	return (
		<Box sx={ { mb: 2.5 } }>
			<Stack direction="row" alignItems="center" justifyContent="space-between" sx={ { mb: 0.75 } }>
				<Typography sx={ { fontSize: 11, fontWeight: 700, textTransform: 'uppercase', letterSpacing: '0.04em', color: tokens.muted2 } }>{ title }</Typography>
				{ action || null }
			</Stack>
			{ children }
		</Box>
	);
}

function DRow( { label, value, mono } ) {
	return (
		<Stack direction="row" justifyContent="space-between" sx={ { py: 0.25 } }>
			<Typography sx={ { color: tokens.muted, fontSize: 13.5 } }>{ label }</Typography>
			<Typography sx={ { color: tokens.ink, fontSize: 13.5, fontFamily: mono ? 'monospace' : 'inherit', wordBreak: 'break-all', textAlign: 'right', ml: 2 } }>{ value }</Typography>
		</Stack>
	);
}

// Full order detail: customer, items, payment (+Stripe id), receipt email log
// with resend, and the status/payment history trail.
function OrderDetail( { order, money, onTakePayment, onClose, onResend, onCancel, onPrint, onRefund, onAmend } ) {
	const toast = useToast();
	const m = O_STATUS.find( ( s ) => s.key === order.status ) || O_STATUS[ 0 ];
	// Amending money is a manager action (same permission as refunds/voids).
	const canAmendPay = ! window.DINEKIT || ! window.DINEKIT.caps || !! window.DINEKIT.caps.refunds;
	const [ retypeIdx, setRetypeIdx ] = useState( -1 ); // payment row showing the swap-method chips
	const [ retypeWhy, setRetypeWhy ] = useState( '' ); // optional reason for a method change
	const pay = PAYMENT[ order.payment ];
	const fmt = ( iso ) => { try { return new Date( iso ).toLocaleString(); } catch ( e ) { return iso; } };
	const hasBar = ( order.items || [] ).some( ( li ) => li.station === 'bar' );
	const hasKitchen = ( order.items || [] ).some( ( li ) => li.station !== 'bar' );
	// Manager override: cancel + refund/release even after an order was accepted.
	// Gated on the same permission the server enforces, so a role without it is
	// never offered an action that would come back 403.
	const canCancel = canAmendPay && ! [ 'cancelled', 'completed' ].includes( order.status ) && ( ! ( order.tenders || [] ).length || 'refunded' === order.payment );
	const refundable = [ 'paid', 'authorized', 'pending' ].includes( order.payment );
	const [ confirm, setConfirm ] = useState( null );
	// Partial refund: pick specific lines, or leave all unticked to refund it all.
	const [ refundOpen, setRefundOpen ] = useState( false );
	const [ refundSel, setRefundSel ] = useState( () => new Set() );
	const canPartRefund = canAmendPay && [ 'paid', 'part_refunded' ].includes( order.payment );
	const refundLines = ( order.items || [] ).map( ( li, i ) => ( { li, i } ) ).filter( ( x ) => ! x.li.refunded );
	const selAmount = refundLines.filter( ( x ) => refundSel.has( x.i ) ).reduce( ( s, x ) => s + Number( x.li.lineTotal || 0 ), 0 );
	const [ refundReason, setRefundReason ] = useState( '' );
	const [ refundNote, setRefundNote ] = useState( '' );
	const toggleRefund = ( i ) => setRefundSel( ( prev ) => { const n = new Set( prev ); if ( n.has( i ) ) { n.delete( i ); } else { n.add( i ); } return n; } );
	return (
		<>
		<Box sx={ { p: 3 } }>
			<Stack direction="row" alignItems="center" justifyContent="space-between" sx={ { mb: 2 } }>
				<Typography variant="h6" sx={ { fontSize: 18 } }>{ sprintf( __( 'Order #%s' ), order.number ) }</Typography>
				<IconButton size="small" onClick={ onClose }><CloseIcon fontSize="small" /></IconButton>
			</Stack>
			<Stack direction="row" spacing={ 1 } sx={ { mb: 2 } }>
				<Chip label={ m.label } size="small" sx={ { fontWeight: 600, color: m.fg, bgcolor: m.bg } } />
				{ pay && <Chip label={ pay.label } size="small" sx={ { fontWeight: 600, color: pay.fg, bgcolor: pay.bg } } /> }
			</Stack>

			{ canCancel && (
				<Button
					size="small"
					variant="outlined"
					color="error"
					onClick={ () => setConfirm( {
						title: refundable ? __( 'Cancel & refund this order?' ) : __( 'Cancel this order?' ),
						message: refundable ? __( 'The order is cancelled and the payment is refunded (or the hold released).' ) : __( 'This order will be cancelled.' ),
						confirmLabel: refundable ? __( 'Cancel & refund' ) : __( 'Cancel order' ),
						onConfirm: onCancel,
					} ) }
					sx={ { mb: 2 } }
				>
					{ refundable ? __( 'Cancel & refund' ) : __( 'Cancel order' ) }
				</Button>
			) }

			{ /* A served/completed order can still be refunded (post-meal issue) without cancelling it — whole order or selected items. */ }
			{ ! canCancel && canPartRefund && (
				<Button
					size="small"
					variant="outlined"
					color="error"
					onClick={ () => { setRefundSel( new Set() ); setRefundReason( '' ); setRefundNote( '' ); setRefundOpen( true ); } }
					data-dk="drawer-refund"
					sx={ { mb: 2 } }
				>
					{ __( 'Refund…' ) }
				</Button>
			) }

			{ order.refundDue && (
				<Box sx={ { mb: 2, p: 1.5, borderRadius: 2, bgcolor: tokens.redSoft } }>
					<Typography sx={ { fontSize: 13, color: tokens.red, fontWeight: 600 } }>{ __( 'A refund is owed but could not be processed automatically — refund the customer in Stripe.' ) }</Typography>
				</Box>
			) }

			{ /* The customer's note first — allergies and requests must never be
			     buried under items and totals. */ }
			{ order.notes && (
				<Box sx={ { mb: 2, p: 1.25, borderRadius: '10px', bgcolor: tokens.amberSoft, border: `1px solid ${ tokens.amber }` } }>
					<Typography sx={ { fontSize: 11, fontWeight: 700, letterSpacing: '0.05em', textTransform: 'uppercase', color: tokens.amber } }>{ __( 'Customer note' ) }</Typography>
					<Typography sx={ { fontSize: 13.5, fontWeight: 600, color: tokens.ink, mt: 0.25 } }>“{ order.notes }”</Typography>
				</Box>
			) }

			<DSection title={ __( 'Customer' ) }>
				<DRow label={ __( 'Name' ) } value={ order.name || '—' } />
				{ order.phone && <DRow label={ __( 'Phone' ) } value={ order.phone } /> }
				{ order.email && <DRow label={ __( 'Email' ) } value={ order.email } /> }
				<DRow label={ __( 'Collection' ) } value={ order.when === 'asap' ? __( 'ASAP' ) : order.when } />
				{ order.source && <DRow label={ __( 'Source' ) } value={ sourceLabel( order.source ) } /> }
				{ order.guestLanguage && <DRow label={ __( 'Guest was reading' ) } value={ order.guestLanguage.name } /> }
			</DSection>

			<DSection title={ __( 'Items' ) }>
				<Stack spacing={ 0.75 }>
					{ order.items.map( ( li, i ) => {
						const extra = [ li.priceLabel ].concat( ( li.chosen || [] ).map( ( c ) => c.label ) ).concat( ( li.removed || [] ).map( ( r ) => sprintf( __( 'no %s' ), r ) ) ).filter( Boolean );
						return (
							<Stack key={ i } direction="row" justifyContent="space-between" spacing={ 2 }>
								<Typography sx={ { fontSize: 13.5 } }>{ li.qty }× { li.title }{ extra.length ? ` (${ extra.join( ', ' ) })` : '' }{ li.comped ? ' · ' + __( 'Complimentary' ) : '' }{ li.refunded ? ' · ' + __( 'Refunded' ) : '' }</Typography>
								<Typography sx={ { fontSize: 13.5, fontWeight: 650, whiteSpace: 'nowrap', textDecoration: li.comped ? 'line-through' : 'none' } }>{ money( li.lineTotal ) }</Typography>
							</Stack>
						);
					} ) }
					<Divider sx={ { my: 0.5 } } />
					{ Number( order.service ) > 0 && (
						<Stack direction="row" justifyContent="space-between" sx={ { fontSize: 13.5 } }>
							<span>{ __( 'Service' ) }</span><span>{ money( order.service ) }</span>
						</Stack>
					) }
					{ Number( order.tip ) > 0 && (
						<Stack direction="row" justifyContent="space-between" sx={ { fontSize: 13.5 } }>
							<span>{ __( 'Tip' ) }</span><span>{ money( order.tip ) }</span>
						</Stack>
					) }
					{ /* Each discount and complimentary item: who, why. */ }
					{ ( order.adjustments || [] ).map( ( a ) => (
						<Box key={ a.id } data-dk="drawer-adjustment">
							<Stack direction="row" justifyContent="space-between" sx={ { fontSize: 13.5 } }>
								<span>{ adjustmentLabel( a ) }</span><span>−{ money( a.amount ) }</span>
							</Stack>
							{ ( reasonText( a ) || a.byName ) && (
								<Typography sx={ { fontSize: 12, color: tokens.muted } }>{ [ reasonText( a ), a.byName ].filter( Boolean ).join( ' · ' ) }</Typography>
							) }
						</Box>
					) ) }
					{ Number( order.taxAdded ) > 0 && (
						<Stack direction="row" justifyContent="space-between" sx={ { fontSize: 13.5 } }>
							<span>{ __( 'Tax' ) }</span><span>{ money( order.taxAdded ) }</span>
						</Stack>
					) }
					<Stack direction="row" justifyContent="space-between" sx={ { fontWeight: 700 } }>
						<span>{ __( 'Total' ) }</span><span>{ money( order.grandTotal ) }</span>
					</Stack>
				</Stack>
			</DSection>

			{ /* Items taken off the bill: never silent. */ }
			{ ( order.removedLines || [] ).length > 0 && (
				<DSection title={ __( 'Taken off the bill' ) }>
					<Stack spacing={ 0.5 } data-dk="drawer-removed">
						{ order.removedLines.map( ( r, i ) => (
							<Box key={ i }>
								<Stack direction="row" justifyContent="space-between" sx={ { fontSize: 13.5 } }>
									<span>{ r.qty }× { r.title }{ r.fired ? ' · ' + __( 'already sent to the kitchen' ) : '' }</span>
									<span style={ { textDecoration: 'line-through' } }>{ money( r.lineTotal ) }</span>
								</Stack>
								<Typography sx={ { fontSize: 12, color: tokens.muted } }>
									{ [ r.at ? new Date( r.at ).toLocaleString() : '', r.byName, r.afterPaid ? __( 'after a part payment' ) : '', r.reason ].filter( Boolean ).join( ' · ' ) }
								</Typography>
							</Box>
						) ) }
					</Stack>
				</DSection>
			) }

			{ order.notes && (
				<DSection title={ __( 'Notes' ) }>
					<Typography sx={ { fontSize: 13, fontStyle: 'italic', color: tokens.ink2 } }>“{ order.notes }”</Typography>
				</DSection>
			) }

			<DSection title={ __( 'Payment' ) }>
				<DRow label={ __( 'Status' ) } value={ pay ? pay.label : ( order.payment || '—' ) } />
				{ order.receiptNo && <DRow label={ __( 'Receipt no.' ) } value={ order.receiptNo } /> }
				{ ( order.tenders || [] ).length > 0 && (
					<Button size="small" variant="outlined" onClick={ () => printReceipt( order, 0, money ).then( ( printed ) => printed || toast.error( __( 'The receipt was not printed. Check the printer (or allow pop-ups) and try again.' ) ) ) } sx={ { mt: 1, mr: 1 } } data-dk="drawer-print-receipt">{ __( 'Print receipt' ) }</Button>
				) }
				{ ( order.receiptLog || [] ).length > 0 && (
					<Box data-dk="receipt-log" sx={ { mt: 0.5 } }>
						{ order.receiptLog.slice( -5 ).map( ( e, i ) => (
							<Typography key={ i } sx={ { fontSize: 12, color: tokens.muted } }>
								{ new Date( e.at ).toLocaleString() } · { e.how === 'email' ? __( 'Email sent' ) : ( e.copy ? __( 'Sent to printer (copy)' ) : __( 'Sent to printer' ) ) }{ e.by ? ' · ' + e.by : '' }
							</Typography>
						) ) }
						{ /* We can see the print being started, not paper coming out. */ }
						<Typography sx={ { fontSize: 11.5, color: tokens.muted, fontStyle: 'italic' } }>{ __( 'Logged when a print is started. DineKit can’t see whether the printer actually printed it.' ) }</Typography>
					</Box>
				) }
				{ canTakePayment( order ) && onTakePayment && (
					<Button size="small" variant="contained" onClick={ onTakePayment } sx={ { mt: 1 } }>{ __( 'Take payment' ) }</Button>
				) }
				{ /* Every payment taken, each removable by a manager — the fix for
				     "pressed cash with the wrong amount". Removing one that leaves
				     the bill uncovered reopens a settled dine-in tab. */ }
				{ ( order.tenders || [] ).length > 0 && (
					<Stack spacing={ 0.5 } sx={ { mt: 1 } }>
						{ order.tenders.map( ( t, i ) => (
							<Box key={ i }>
								<Stack direction="row" alignItems="center" spacing={ 1 } >
									<Typography sx={ { fontSize: 13, color: tokens.ink2 } }>{ tenderLabel( t.type ) } · { money( Number( t.amount ) ) }</Typography>
									<Box sx={ { flex: 1 } } />
									{ canAmendPay && onAmend && (
										<Button size="small" onClick={ () => setRetypeIdx( retypeIdx === i ? -1 : i ) }>{ __( 'Change' ) }</Button>
									) }
									{ canAmendPay && onAmend && (
										<Button
											size="small"
											color="error"
											onClick={ () => setConfirm( {
												title: __( 'Remove this payment?' ),
												message: sprintf( __( 'The %1$s payment of %2$s comes off order #%3$s. If the bill is no longer covered, a settled tab reopens on its table.' ), tenderWord( t.type ), money( Number( t.amount ) ), order.number ),
												confirmLabel: __( 'Remove payment' ),
												onConfirm: () => onAmend( { action: 'remove_tender', tenderIndex: i, tenderType: t.type, amount: t.amount } ),
											} ) }
										>
											{ __( 'Remove' ) }
										</Button>
									) }
								</Stack>
								{ retypeIdx === i && (
									<Stack direction="row" spacing={ 0.75 } alignItems="center" flexWrap="wrap" useFlexGap sx={ { mt: 0.5 } }>
										<Typography sx={ { fontSize: 12, color: tokens.muted } }>{ __( 'Was actually…' ) }</Typography>
										{ [ 'cash', 'card', 'voucher', 'comp', 'account' ].filter( ( ty ) => ty !== t.type && ( 'voucher' !== ty || false !== ( window.DINEKIT || {} ).vouchers ) ).map( ( ty ) => (
											<Chip key={ ty } label={ tenderLabel( ty ) } size="small" onClick={ () => { setRetypeIdx( -1 ); onAmend( { action: 'retype_tender', tenderIndex: i, tenderType: t.type, amount: t.amount, newType: ty, reason: retypeWhy } ); setRetypeWhy( '' ); } } sx={ { cursor: 'pointer', fontWeight: 600, bgcolor: tokens.soft, color: tokens.ink2, '&:hover': { bgcolor: tokens.accentSoft, color: tokens.accentDark } } } />
										) ) }
										<Box component="input" data-dk="retype-reason" placeholder={ __( 'Reason (optional)' ) } value={ retypeWhy } onChange={ ( e ) => setRetypeWhy( e.target.value ) } sx={ { width: 170, px: 1, py: 0.25, border: `1px solid ${ tokens.border2 }`, borderRadius: '7px', fontFamily: 'inherit', fontSize: 12.5, boxShadow: 'none', outline: 'none' } } />
									</Stack>
								) }
							</Box>
						) ) }
					</Stack>
				) }
				{ canAmendPay && onAmend && 'dine_in' === order.channel && 'completed' === order.status && (
					<Button
						size="small"
						variant="outlined"
						sx={ { mt: 1 } }
						onClick={ () => setConfirm( {
							title: __( 'Reopen this tab?' ),
							message: order.table
								? sprintf( __( 'Order #%1$s goes back onto %2$s as an open tab — settle it again when it\'s right.' ), order.number, order.table )
								: sprintf( __( 'Order #%s goes back onto its table as an open tab — settle it again when it\'s right.' ), order.number ),
							confirmLabel: __( 'Reopen tab' ),
							onConfirm: () => onAmend( { action: 'reopen' } ),
						} ) }
					>
						{ __( 'Reopen tab' ) }
					</Button>
				) }
				{ order.pi && (
					<DRow
						label="Stripe" // wording-ignore
						mono
						value={
							<Box
								component="a"
								href={ `https://dashboard.stripe.com/${ api.config.stripeMode === 'live' ? '' : 'test/' }payments/${ order.pi }` }
								target="_blank"
								rel="noopener"
								sx={ { color: tokens.accent, textDecoration: 'none', '&:hover': { textDecoration: 'underline' } } }
							>
								{ order.pi } ↗
							</Box>
						}
					/>
				) }
			</DSection>

			<DSection title={ __( 'Tickets' ) }>
				<Stack direction="row" spacing={ 1 } flexWrap="wrap" useFlexGap>
					<Button size="small" variant="outlined" onClick={ () => onPrint( 'all' ) }>{ __( 'Print ticket' ) }</Button>
					{ hasKitchen && hasBar && <Button size="small" variant="outlined" onClick={ () => onPrint( 'kitchen' ) }>{ __( 'Kitchen only' ) }</Button> }
					{ hasBar && <Button size="small" variant="outlined" onClick={ () => onPrint( 'bar' ) }>{ __( 'Bar only' ) }</Button> }
				</Stack>
				{ order.printed && <Typography sx={ { fontSize: 12.5, color: tokens.muted, mt: 0.75 } }>{ sprintf( __( 'Last printed %s' ), fmt( order.printed ) ) }</Typography> }
			</DSection>

			<DSection title={ __( 'Receipt email' ) } action={ order.email ? <Button size="small" startIcon={ <ReplayIcon /> } onClick={ onResend }>{ __( 'Resend' ) }</Button> : null }>
				{ ( order.emailLog || [] ).length === 0 ? (
					<Typography sx={ { fontSize: 13, color: tokens.muted } }>{ __( 'No emails sent yet.' ) }</Typography>
				) : (
					<Stack spacing={ 0.5 }>
						{ order.emailLog.map( ( e, i ) => (
							<Stack key={ i } direction="row" alignItems="center" spacing={ 1 } sx={ { color: tokens.muted } }>
								{ e.ok ? <CheckCircleIcon sx={ { fontSize: 15, color: tokens.green } } /> : <ErrorOutlineIcon sx={ { fontSize: 15, color: tokens.red } } /> }
								<Typography sx={ { fontSize: 12.5 } }>{ emailTypeLabel( e.type ) } → { e.to || '—' }</Typography>
								<Box sx={ { flex: 1 } } />
								<Typography sx={ { fontSize: 12 } }>{ fmt( e.t ) }</Typography>
							</Stack>
						) ) }
					</Stack>
				) }
			</DSection>

			<DSection title={ __( 'History' ) }>
				<Stack spacing={ 0.5 }>
					{ ( order.history || [] ).map( ( h, i ) => (
						<Stack key={ i } direction="row" spacing={ 1 }>
							<Typography sx={ { color: tokens.muted2, minWidth: 130, fontSize: 12 } }>{ fmt( h.t ) }</Typography>
							<Typography sx={ { color: tokens.ink2, fontSize: 12.5 } }>{ h.e }</Typography>
						</Stack>
					) ) }
				</Stack>
			</DSection>
		</Box>
		<ConfirmDialog
			open={ !! confirm }
			title={ ( confirm || {} ).title }
			message={ ( confirm || {} ).message }
			confirmLabel={ ( confirm || {} ).confirmLabel }
			onConfirm={ () => { const fn = confirm && confirm.onConfirm; setConfirm( null ); if ( fn ) { fn(); } } }
			onCancel={ () => setConfirm( null ) }
		/>
		<ConfirmDialog
			open={ refundOpen }
			title={ __( 'Refund' ) }
			message={ refundSel.size ? __( 'Refunding just the ticked items.' ) : __( 'Leave everything unticked to refund the whole order, or tick specific items for a partial refund.' ) }
			confirmLabel={ refundSel.size ? sprintf( __( 'Refund %s' ), money( selAmount ) ) : __( 'Refund whole order' ) }
			onConfirm={ () => { const lines = Array.from( refundSel ); setRefundOpen( false ); onRefund( lines, { reasonCode: refundReason, reasonNote: refundNote } ); } }
			onCancel={ () => setRefundOpen( false ) }
			details={
				<>
				{ refundLines.length ? (
					<Stack spacing={ 0.5 } sx={ { maxHeight: 260, overflowY: 'auto' } }>
						{ refundLines.map( ( { li, i } ) => li.comped ? null : (
							<Stack key={ i } direction="row" alignItems="center" spacing={ 1 } sx={ { py: 0.25 } }>
								<Checkbox size="small" checked={ refundSel.has( i ) } onChange={ () => toggleRefund( i ) } sx={ { p: 0.25 } } />
								<Typography sx={ { flex: 1, fontSize: 13 } }>{ li.qty }× { li.title }{ li.priceLabel ? ` (${ li.priceLabel })` : '' }</Typography>
								<Typography sx={ { fontSize: 13, fontWeight: 600, fontVariantNumeric: 'tabular-nums' } }>{ money( li.lineTotal ) }</Typography>
							</Stack>
						) ) }
						{ ( order.items || [] ).some( ( li ) => li.refunded ) && (
							<Typography sx={ { fontSize: 11.5, color: tokens.muted, pt: 0.5 } }>{ __( 'Already-refunded items are hidden.' ) }</Typography>
						) }
						{ ( order.items || [] ).some( ( li ) => li.comped ) && (
							<Typography sx={ { fontSize: 11.5, color: tokens.muted, pt: 0.5 } }>{ __( 'Complimentary items were not paid for, so they are not listed.' ) }</Typography>
						) }
						{ Number( order.discount ) > 0 && ( order.adjustments || [] ).some( ( a ) => 'comp' !== a.kind ) && (
							<Typography sx={ { fontSize: 11.5, color: tokens.muted, pt: 0.5 } }>{ __( 'This bill had a discount, so each item gives back the price the guest actually paid for it.' ) }</Typography>
						) }
					</Stack>
				) : null }
				{ /* Why (optional): saved with the refund's payment record. */ }
				<Stack direction="row" spacing={ 1 } sx={ { mt: 1.5 } } flexWrap="wrap" useFlexGap>
					<Box component="select" data-dk="refund-reason" aria-label={ __( 'Reason (optional)' ) } value={ refundReason } onChange={ ( e ) => setRefundReason( e.target.value ) }
						sx={ { px: 1, py: 0.6, border: `1px solid ${ tokens.border2 }`, borderRadius: '8px', fontFamily: 'inherit', fontSize: 13.5, bgcolor: '#fff' } }>
						<option value="">{ __( 'Reason (optional)' ) }</option>
						{ ADJUST_REASONS.map( ( r ) => <option key={ r.key } value={ r.key }>{ r.label }</option> ) }
					</Box>
					<Box component="input" type="text" maxLength={ 200 } data-dk="refund-note" placeholder={ __( 'Note (optional)' ) } value={ refundNote } onChange={ ( e ) => setRefundNote( e.target.value ) }
						sx={ { flex: 1, minWidth: 140, px: 1, py: 0.6, border: `1px solid ${ tokens.border2 }`, borderRadius: '8px', fontFamily: 'inherit', fontSize: 13.5, bgcolor: '#fff' } } />
				</Stack>
				</>
			}
		/>
		</>
	);
}
