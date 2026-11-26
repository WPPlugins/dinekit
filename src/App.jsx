import React, { useState, useEffect } from 'react';
import { Box, CircularProgress, Alert, Modal, Snackbar } from './ui';
import { NewBooking } from './components/BookingsView';
import RestaurantMenuIcon from '@mui/icons-material/RestaurantMenu';
import PaletteIcon from '@mui/icons-material/Palette';
import QrCode2Icon from '@mui/icons-material/QrCode2';
import ScheduleIcon from '@mui/icons-material/Schedule';
import SettingsIcon from '@mui/icons-material/Settings';
import EventNoteIcon from '@mui/icons-material/EventNote';
import GridViewIcon from '@mui/icons-material/GridView';
import ExtensionIcon from '@mui/icons-material/Extension';
import CelebrationIcon from '@mui/icons-material/Celebration';
import PeopleAltIcon from '@mui/icons-material/PeopleAlt';
import StarBorderIcon from '@mui/icons-material/StarBorder';
import BadgeIcon from '@mui/icons-material/Badge';
import ReceiptLongIcon from '@mui/icons-material/ReceiptLong';
import PointOfSaleIcon from '@mui/icons-material/PointOfSale';
import RestaurantIcon from '@mui/icons-material/Restaurant';
import KitchenView from './components/KitchenView';
import SpaceDashboardIcon from '@mui/icons-material/SpaceDashboard';
import InsightsIcon from '@mui/icons-material/Insights';
import { tokens } from './theme';
import { useDineKit } from './data/useDineKit';
import { useRoute } from './lib/useRoute';
import { __, sprintf } from './lib/i18n';
import Sidebar from './components/Sidebar';
import Topbar from './components/Topbar';
import MenuBuilder from './components/MenuBuilder';
import HoursEditor from './components/HoursEditor';
import QRView from './components/QRView';
import DesignView from './components/DesignView';
import SettingsView from './components/SettingsView';
import BookingsView from './components/BookingsView';
import FloorPlan from './components/FloorPlan';
import IntegrationsView from './components/IntegrationsView';
import EventsView from './components/EventsView';
import GuestsView from './components/GuestsView';
import ReviewsView from './components/ReviewsView';
import StaffView from './components/StaffView';
import OrdersView from './components/OrdersView';
import POSView from './components/POSView';
import EmailsView from './components/EmailsView';
import WordingView from './components/WordingView';
import LanguagesView from './components/LanguagesView';
import TranslateIcon from '@mui/icons-material/Translate';
import LanguageIcon from '@mui/icons-material/Language';
import MailOutlineIcon from '@mui/icons-material/MailOutline';
import DashboardView from './components/DashboardView';
import ReportsView from './components/ReportsView';
import AccessView from './components/AccessView';
import AuditView from './components/AuditView';
import LockIcon from '@mui/icons-material/Lock';
import HistoryIcon from '@mui/icons-material/History';
import SupportAgentIcon from '@mui/icons-material/SupportAgent';
import SupportView from './components/SupportView';
import Wizard from './components/Wizard';
import { startSync, useOnline, usePendingWrites } from './lib/useSync';
import CloudOffIcon from '@mui/icons-material/CloudOff';

// Grouped so the sidebar reads like a product, not a feature dump.
const NAV = [
	{ key: 'home', label: __( 'Home' ), icon: <SpaceDashboardIcon fontSize="small" /> },
	{ key: 'reports', label: __( 'Reports' ), icon: <InsightsIcon fontSize="small" /> },
	{ group: __( 'Front of house' ) },
	{ key: 'bookings', label: __( 'Bookings' ), icon: <EventNoteIcon fontSize="small" /> },
	{ key: 'floor', label: __( 'Floor Plan' ), icon: <GridViewIcon fontSize="small" /> },
	{ key: 'orders', label: __( 'Orders' ), icon: <ReceiptLongIcon fontSize="small" /> },
	{ key: 'kds', label: __( 'Kitchen Display' ), icon: <RestaurantIcon fontSize="small" /> },
	{ key: 'pos', label: __( 'Take Order' ), icon: <PointOfSaleIcon fontSize="small" /> },
	{ key: 'events', label: __( 'Events' ), icon: <CelebrationIcon fontSize="small" /> },
	{ key: 'guests', label: __( 'Guests' ), icon: <PeopleAltIcon fontSize="small" /> },
	{ key: 'reviews', label: __( 'Reviews' ), icon: <StarBorderIcon fontSize="small" /> },
	{ key: 'staff', label: __( 'Staff' ), icon: <BadgeIcon fontSize="small" /> },
	{ group: __( 'Menu' ) },
	{ key: 'builder', label: __( 'Menu Builder' ), icon: <RestaurantMenuIcon fontSize="small" /> },
	{ key: 'design', label: __( 'Design & Preview' ), icon: <PaletteIcon fontSize="small" /> },
	{ key: 'qr', label: __( 'QR Code' ), icon: <QrCode2Icon fontSize="small" /> },
	{ group: __( 'Setup' ) },
	// Hours live under Setup, not Menu: they describe the venue (bookings,
	// ordering cutoffs, the open/closed banner) — a reviewer read "Opening
	// Hours inside Menu" as a filing mistake, and he had a point.
	{ key: 'hours', label: __( 'Opening Hours' ), icon: <ScheduleIcon fontSize="small" /> },
	{ key: 'integrations', label: __( 'Integrations' ), icon: <ExtensionIcon fontSize="small" /> },
	{ key: 'emails', label: __( 'Emails' ), icon: <MailOutlineIcon fontSize="small" /> },
	{ key: 'wording', label: __( 'Wording' ), icon: <TranslateIcon fontSize="small" /> },
	{ key: 'languages', label: __( 'Languages' ), icon: <LanguageIcon fontSize="small" /> },
	{ key: 'access', label: __( 'Access Control' ), icon: <LockIcon fontSize="small" /> },
	{ key: 'activity', label: __( 'Activity' ), icon: <HistoryIcon fontSize="small" /> },
	{ key: 'settings', label: __( 'Settings' ), icon: <SettingsIcon fontSize="small" /> },
	{ key: 'support', label: __( 'Support' ), icon: <SupportAgentIcon fontSize="small" /> },
];

// Feature gating by business type.
const DINEIN_ONLY = [ 'bookings', 'floor' ]; // hidden for takeaway-only.
const ORDERING_ONLY = [ 'orders' ];          // hidden for dine-in-only.

// Which access-control permission each nav item needs (maps to window.DINEKIT.caps).
const NAV_PERM = {
	home: 'access', reports: 'reports',
	bookings: 'bookings', floor: 'bookings', guests: 'bookings',
	orders: 'orders', kds: 'orders', pos: 'orders', events: 'events', reviews: 'settings', staff: 'staff',
	builder: 'menu', design: 'menu', qr: 'menu', hours: 'menu',
	integrations: 'settings', emails: 'settings', wording: 'settings', languages: 'settings', access: 'owner', activity: 'staff', settings: 'settings',
	support: 'access',
};

// Full admins/owners see everything; if caps are somehow absent, fail open.
const ALL_CAPS = { access: true, owner: true, menu: true, orders: true, refunds: true, bookings: true, events: true, staff: true, settings: true };

function visibleNav( businessType, caps ) {
	const items = NAV.filter( ( n ) => {
		if ( n.group ) {
			return true; // Resolved in the empty-group pass below.
		}
		if ( 'takeaway' === businessType && DINEIN_ONLY.includes( n.key ) ) {
			return false;
		}
		if ( 'dinein' === businessType && ORDERING_ONLY.includes( n.key ) ) {
			return false;
		}
		const perm = NAV_PERM[ n.key ];
		return ! perm || !! caps[ perm ];
	} );
	// Drop group headers that end up with no items beneath them.
	return items.filter( ( n, i ) => {
		if ( ! n.group ) {
			return true;
		}
		return !! items[ i + 1 ] && ! items[ i + 1 ].group;
	} );
}

export default function App() {
	const { view, itemId, navigate } = useRoute();
	const store = useDineKit();
	// Collapsed is a preference, not a session whim — remember it.
	const [ navCollapsed, setNavCollapsed ] = useState( () => {
		// A saved choice wins. With none, a phone starts with the narrow icon
		// menu: the full one leaves too little room for the screen itself.
		const narrow = typeof window !== 'undefined' && window.innerWidth < 600;
		try {
			const saved = window.localStorage.getItem( 'dinekitNavCollapsed' );
			return null === saved ? narrow : '1' === saved;
		} catch ( e ) {
			return narrow;
		}
	} );
	const toggleNavCollapsed = () => {
		setNavCollapsed( ( v ) => {
			try {
				window.localStorage.setItem( 'dinekitNavCollapsed', v ? '0' : '1' );
			} catch ( e ) {
				// Private-mode storage failures just lose the preference.
			}
			return ! v;
		} );
	};
	// Global quick-capture from the "+ New" button: pops the booking/walk-in
	// form over WHATEVER screen is open (phone rings mid-floor-plan), then
	// drops you back exactly where you were.
	const [ quickAdd, setQuickAdd ] = useState( null ); // null | 'booking' | 'walkin'
	const [ quickMsg, setQuickMsg ] = useState( '' );
	const todayIso = () => {
		const d = new Date();
		const p = ( n ) => ( n < 10 ? '0' : '' ) + n;
		return `${ d.getFullYear() }-${ p( d.getMonth() + 1 ) }-${ p( d.getDate() ) }`;
	};
	const nowSlot = () => {
		const d = new Date();
		const min = Math.round( ( d.getHours() * 60 + d.getMinutes() ) / 15 ) * 15;
		const p = ( n ) => ( n < 10 ? '0' : '' ) + n;
		return p( Math.floor( ( min % 1440 ) / 60 ) ) + ':' + p( min % 60 );
	};

	// Boot the shared live-sync poller once, so every screen can react to changes
	// made on other tablets without pounding the server on individual timers.
	useEffect( () => {
		startSync();
	}, [] );

	// Keep wp-admin's own DineKit submenu highlighting the current screen.
	// WordPress can only mark the entry the page LOADED on; after that the
	// route changes client-side (hash), so the sidebar is synced from here.
	useEffect( () => {
		const menu = document.getElementById( 'toplevel_page_dinekit' );
		if ( ! menu ) {
			return; // Standalone/PWA shell — no wp-admin chrome to sync.
		}
		menu.querySelectorAll( '.wp-submenu li' ).forEach( ( li ) => {
			const link = li.querySelector( 'a' );
			if ( ! link ) {
				return;
			}
			const hash = ( link.getAttribute( 'href' ) || '' ).split( '#' )[ 1 ];
			const target = hash ? hash.replace( /^\//, '' ) : 'home';
			li.classList.toggle( 'current', target === view );
			link.classList.toggle( 'current', target === view );
		} );
	}, [ view ] );

	// First run: guide the owner through the setup wizard before anything else.
	if ( ! store.loading && store.data && ! store.data.onboarded ) {
		return (
			<Box sx={ { minHeight: 'calc(100vh - 32px)', bgcolor: tokens.bg, p: 4 } }>
				<Wizard />
			</Box>
		);
	}

	const caps = ( window.DINEKIT && window.DINEKIT.caps ) || ALL_CAPS;
	const nav = visibleNav( store.data && store.data.businessType, caps );
	const activeView = nav.some( ( n ) => n.key === view ) ? view : 'home';
	// Installed/standalone app has no wp-admin bar, so fill the full viewport.
	const standalone = !! ( window.DINEKIT && window.DINEKIT.standalone );
	const shellHeight = standalone ? '100vh' : 'calc(100vh - 32px)'; // wording-ignore

	return (
		<Box sx={ { display: 'flex', minHeight: shellHeight, bgcolor: tokens.bg } }>
			{ /* Inside wp-admin, WordPress's own sidebar carries the full
			     DineKit submenu — showing the rail as well means two menus
			     saying the same thing (a reviewer called it, and he was
			     right). The rail is the standalone app's navigation. */ }
			{ standalone && (
				<Sidebar
					nav={ nav }
					view={ activeView }
					onChange={ ( key ) => navigate( key ) }
					collapsed={ navCollapsed }
					onToggleCollapse={ toggleNavCollapsed }
				/>
			) }

			<Box sx={ { flex: 1, minWidth: 0, display: 'flex', flexDirection: 'column' } }>
				<Topbar
					saveStatus={ store.saveStatus }
					title={ ( NAV.find( ( n ) => n.key === activeView ) || {} ).label }
					navigate={ navigate }
					businessType={ store.data && store.data.businessType }
					onQuick={ setQuickAdd }
				/>

				<Modal open={ !! quickAdd } onClose={ () => setQuickAdd( null ) }>
					{ !! quickAdd && (
						<NewBooking
							bare
							walkIn={ 'walkin' === quickAdd }
							initialDate={ todayIso() }
							initialTime={ 'walkin' === quickAdd ? nowSlot() : undefined }
							onCreated={ ( b ) => {
								setQuickAdd( null );
								setQuickMsg(
									b && b.assignedNote
										? sprintf( __( 'Booked · %1$s — %2$s' ), b.table || '', b.assignedNote )
										: [ __( 'Booked' ), b && b.table, b && b.time ].filter( Boolean ).join( ' · ' )
								);
							} }
							onCancel={ () => setQuickAdd( null ) }
						/>
					) }
				</Modal>
				<Snackbar
					open={ !! quickMsg }
					autoHideDuration={ 3500 }
					onClose={ () => setQuickMsg( '' ) }
					message={ quickMsg }
					anchorOrigin={ { vertical: 'bottom', horizontal: 'center' } }
				/>

				<OfflineBanner />

				<Box sx={ { flex: 1, p: { xs: 2, sm: 3, md: 4 }, overflow: 'auto', minWidth: 0 } }>
					{ store.loading && (
						<Box sx={ { display: 'flex', justifyContent: 'center', mt: 10 } }>
							<CircularProgress />
						</Box>
					) }

					{ store.error && ! store.loading && (
						<Alert severity="error" sx={ { mb: 3 } }>
							{ store.error }
						</Alert>
					) }

					{ ! store.loading && store.data && (
						<Box
							key={ activeView }
							sx={ {
								'@keyframes dinekitViewIn': {
									from: { opacity: 0, transform: 'translateY(6px)' },
									to: { opacity: 1, transform: 'none' },
								},
								animation: 'dinekitViewIn 0.24s cubic-bezier(0.22, 1, 0.36, 1) both',
								'@media (prefers-reduced-motion: reduce)': { animation: 'none' },
							} }
						>
							{ activeView === 'home' && <DashboardView navigate={ navigate } /> }
							{ activeView === 'reports' && <ReportsView businessType={ store.data.businessType } /> }
							{ activeView === 'builder' && (
								<MenuBuilder
									store={ store }
									openItemId={ itemId }
									onOpenItem={ ( id ) => navigate( 'builder', id ) }
								/>
							) }
							{ activeView === 'design' && <DesignView /> }
							{ activeView === 'hours' && <HoursEditor /> }
							{ activeView === 'qr' && <QRView /> }
							{ activeView === 'orders' && <OrdersView /> }
							{ activeView === 'kds' && <KitchenView /> }
						{ activeView === 'pos' && <POSView /> }
							{ activeView === 'bookings' && <BookingsView /> }
							{ activeView === 'floor' && <FloorPlan /> }
							{ activeView === 'events' && <EventsView /> }
							{ activeView === 'guests' && <GuestsView /> }
							{ activeView === 'reviews' && <ReviewsView /> }
							{ activeView === 'staff' && <StaffView /> }
							{ activeView === 'integrations' && <IntegrationsView /> }
							{ activeView === 'emails' && <EmailsView /> }
							{ activeView === 'wording' && <WordingView /> }
							{ activeView === 'languages' && <LanguagesView navigate={ navigate } /> }
							{ activeView === 'access' && <AccessView /> }
							{ activeView === 'activity' && <AuditView /> }
							{ activeView === 'settings' && <SettingsView /> }
							{ activeView === 'support' && <SupportView openTicketId={ itemId } /> }
						</Box>
					) }
				</Box>
			</Box>
		</Box>
	);
}

// A thin bar that appears only when the connection drops, so staff know the app
// is offline. Detection is the heartbeat-aware signal from useSync (a failed
// heartbeat flips it, not just the browser flag).
function OfflineBanner() {
	const online = useOnline();
	const queued = usePendingWrites();

	// Stay up after the connection returns while writes are still draining —
	// "back online" is not the same as "your orders are safe on the server", and
	// staff need to see the difference before they close the tablet.
	if ( online && queued === 0 ) {
		return null;
	}
	const syncing = online && queued > 0;
	return (
		<Box
			role="status"
			sx={ {
				display: 'flex',
				alignItems: 'center',
				gap: 1,
				px: 2,
				py: 1,
				bgcolor: syncing ? tokens.accentSoft : tokens.amberSoft,
				borderBottom: `1px solid ${ syncing ? tokens.accentDark : tokens.amber }`,
				color: syncing ? tokens.accentDark : tokens.amber,
				fontSize: 13,
				fontWeight: 600,
			} }
		>
			<CloudOffIcon sx={ { fontSize: 18 } } />
			{ syncing && ( 1 === queued
				? __( 'Back online — syncing. 1 change is still saving. Keep this tab open.' )
				: sprintf( __( 'Back online — syncing. %d changes are still saving. Keep this tab open.' ), queued ) ) }
			{ ! syncing && 0 === queued && __( 'You’re offline — DineKit will reconnect automatically. Take card payments only once you’re back online.' ) }
			{ ! syncing && 1 === queued && __( 'You’re offline — DineKit will reconnect automatically, and 1 change is saved on this device. Take card payments only once you’re back online.' ) }
			{ ! syncing && queued > 1 && sprintf( __( 'You’re offline — DineKit will reconnect automatically, and %d changes are saved on this device. Take card payments only once you’re back online.' ), queued ) }
		</Box>
	);
}
