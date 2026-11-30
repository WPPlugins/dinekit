import React, { useEffect, useRef, useState } from 'react';
import {
	Box,
	Stack,
	Typography,
	Button,
	TextField,
	Chip,
	CircularProgress,
	Tooltip,
	Switch,
	Snackbar,
	Slider,
	ToggleButton,
	ToggleButtonGroup,
} from '../ui';
import ArrowBackIcon from '@mui/icons-material/ArrowBack';
import ContentCopyIcon from '@mui/icons-material/ContentCopy';
import { tokens } from '../theme';
import { copyToClipboard } from '../lib/copy-text';
import { api } from '../api/client';
import { __, sprintf, tx } from '../lib/i18n';
import Card from './ui/Card';
import PageHeader from './ui/PageHeader';
import BookingExtras from './BookingExtras';

// Restaurant-friendly accent presets for the public widget.
const SWATCHES = [
	'#4f46e5', // DineKit indigo
	'#18181b', // Ink
	'#7f1d1d', // Burgundy
	'#b45309', // Amber
	'#047857', // Forest
	'#0369a1', // Sea
	'#be185d', // Rose
	'#57534e', // Stone
];

export default function BookingSettingsView( { onBack } ) {
	const [ cfg, setCfg ] = useState( null );
	const [ saveState, setSaveState ] = useState( 'idle' );
	const [ copied, setCopied ] = useState( false );
	const debounce = useRef( null );

	// Fixed sittings are typed as text ("18:00, 20:00") and saved as a list.
	const [ fixedText, setFixedText ] = useState( '' );

	useEffect( () => {
		api.getBookingSettings().then( ( c ) => {
			setCfg( c );
			setFixedText( ( c.fixed_times || [] ).join( ', ' ) );
		} );
	}, [] );

	const patch = ( p ) => {
		const next = { ...cfg, ...p };
		setCfg( next );
		clearTimeout( debounce.current );
		setSaveState( 'saving' );
		debounce.current = setTimeout( () => {
			api.saveBookingSettings( next ).then( () => setSaveState( 'saved' ) ).catch( () => setSaveState( 'error' ) );
		}, 500 );
	};

	if ( ! cfg ) {
		return (
			<Box sx={ { display: 'flex', justifyContent: 'center', py: 6 } }>
				<CircularProgress size={ 24 } />
			</Box>
		);
	}

	const num = ( label, key, min, max, help, width = 150 ) => (
		<Box data-setting={ label } sx={ { display: 'inline-flex' } }>
		<TextField
			label={ label }
			type="number"
			size="small"
			value={ cfg[ key ] }
			onChange={ ( e ) => patch( { [ key ]: Math.max( min, Math.min( max, parseInt( e.target.value, 10 ) || min ) ) } ) }
			inputProps={ { min, max } }
			helperText={ help }
			sx={ { width } }
		/>
		</Box>
	);

	const onOff = ( label, key, tip ) => (
		<Stack data-setting={ label } direction="row" alignItems="center" spacing={ 1 }>
			<Switch checked={ !! cfg[ key ] } onChange={ ( e ) => patch( { [ key ]: e.target.checked } ) } />
			{ tip ? (
				<Tooltip title={ tip }>
					<Typography sx={ { fontSize: 14, fontWeight: 600 } }>{ label }</Typography>
				</Tooltip>
			) : (
				<Typography sx={ { fontSize: 14, fontWeight: 600 } }>{ label }</Typography>
			) }
		</Stack>
	);

	const copyShortcode = () => {
		copyToClipboard( '[dinekit_booking]' ).then( () => setCopied( true ) );
	};

	const section = ( title, sub ) => (
		<Box sx={ { mb: 2 } }>
			<Typography sx={ { fontWeight: 650, fontSize: 15, color: tokens.ink } }>{ title }</Typography>
			{ sub && <Typography sx={ { fontSize: 12.5, color: tokens.muted, mt: 0.25 } }>{ sub }</Typography> }
		</Box>
	);

	return (
		<Box>
			<PageHeader
				title={ __( 'Booking settings' ) }
				subtitle={ __( 'The rules behind your diary and the public booking widget.' ) }
				actions={
					/* Save feedback lives in the topbar pill only (no duplicates). */
					<Button startIcon={ <ArrowBackIcon /> } onClick={ onBack } variant="outlined">
						{ __( 'Back to diary' ) }
					</Button>
				}
			/>

			<Stack spacing={ 2 }>
				{ /* ---- Online bookings ---- */ }
				<Card sx={ { p: 2.5 } }>
					{ section( __( 'Online bookings' ), __( 'How requests from your website are taken.' ) ) }
					<Stack direction="row" spacing={ 3 } flexWrap="wrap" useFlexGap>
						{ onOff( __( 'Accept online bookings' ), 'online_enabled' ) }
						{ onOff( __( 'Auto-confirm' ), 'auto_confirm', __( 'On: booked instantly. Off: comes in as a request you confirm.' ) ) }
						{ onOff( __( 'Waitlist when full' ), 'allow_waitlist', __( 'When a slot is full, diners can join the waitlist (penciled in) instead of being turned away.' ) ) }
					</Stack>
					<Box sx={ { mt: 2 } } data-dk="waitlist-auto">
						<Typography sx={ { fontSize: 14, fontWeight: 600, mb: 0.75 } }>{ __( 'When a table frees up' ) }</Typography>
						<ToggleButtonGroup exclusive size="small" value={ cfg.waitlist_auto || 'off' } onChange={ ( e, v ) => v && patch( { waitlist_auto: v } ) }>
							<ToggleButton value="off" sx={ { px: 1.5, textTransform: 'none' } }>{ __( 'Do nothing' ) }</ToggleButton>
							<ToggleButton value="tell" sx={ { px: 1.5, textTransform: 'none' } }>{ __( 'Tell the next guest' ) }</ToggleButton>
							<ToggleButton value="confirm" sx={ { px: 1.5, textTransform: 'none' } }>{ __( 'Confirm and tell them' ) }</ToggleButton>
						</ToggleButtonGroup>
						<Typography sx={ { fontSize: 12.5, color: tokens.muted, mt: 0.75, maxWidth: 640 } }>
							{ 'confirm' === cfg.waitlist_auto
								? __( 'When a booking is cancelled, marked no-show or finishes, the first guest on that day’s waitlist who now fits gets the table: their booking is confirmed and they get the usual confirmation email (and text, if texts are on).' )
								: ( 'tell' === cfg.waitlist_auto
									? __( 'When a booking is cancelled, marked no-show or finishes, the first guest on that day’s waitlist who now fits is emailed (and texted, if the table-ready text is on) to get in touch. You confirm their booking as usual.' )
									: __( 'Guests on the waitlist stay penciled in until you confirm them.' ) ) }
						</Typography>
					</Box>
				</Card>

				{ /* ---- Rules ---- */ }
				<Card sx={ { p: 2.5 } }>
					{ section( __( 'Booking rules' ), __( 'Party sizes, lead times and how long a table is held. Service times come from Opening Hours.' ) ) }
					<Stack direction="row" spacing={ 1.5 } flexWrap="wrap" useFlexGap>
						{ num( __( 'Min party' ), 'min_party', 1, 50 ) }
						{ num( __( 'Max party' ), 'max_party', 1, 100 ) }
						{ num( __( 'Notice (hours)' ), 'min_notice', 0, 720 ) }
						{ num( __( 'Book up to (days)' ), 'max_days_ahead', 1, 730 ) }
					</Stack>
					<Stack direction="row" spacing={ 1.5 } flexWrap="wrap" useFlexGap sx={ { mt: 1.5 } }>
						{ num( __( 'Slot gap (min)' ), 'slot_interval', 5, 240 ) }
						{ num( __( 'Turn time (min)' ), 'turn_time', 15, 480, __( 'How long a table is held' ) ) }
						{ num( __( 'Longer for parties of' ), 'turn_big_party', 0, 100, __( 'Guests or more · 0 = same for all' ), 190 ) }
						{ cfg.turn_big_party > 0 && num( __( 'Their turn time (min)' ), 'turn_big_mins', 15, 600, __( 'How long a large party’s table is held' ), 190 ) }
						{ num( __( 'Buffer (min)' ), 'buffer', 0, 120, __( 'Gap between sittings' ) ) }
						{ num( __( '"Check table" alert (min)' ), 'check_mins', 0, 120, __( 'Flash a table nobody has visited in N min on the Take Order floor · 0 = off' ) ) }
					</Stack>
					<TextField
						label={ __( 'Fixed sitting times (optional)' ) }
						size="small"
						value={ fixedText }
						onChange={ ( e ) => {
							setFixedText( e.target.value );
							patch( { fixed_times: e.target.value.split( /[\s,;]+/ ).filter( Boolean ) } );
						} }
						placeholder="18:00, 20:00" // wording-ignore
						data-dk="booking-fixed-times"
						fullWidth
						sx={ { mt: 1.5, maxWidth: 520 } }
						helperText={ __( 'For set sittings, type the arrival times guests may choose, for example 18:00, 20:00. A service (lunch, dinner) that contains one of these times offers only these times; your other services keep a time every “Slot gap” minutes. Leave empty to offer times all through every service.' ) }
					/>
					<TextField
						label={ __( 'Stop online bookings for today at (optional)' ) }
						size="small"
						type="time"
						value={ cfg.same_day_cutoff || '' }
						onChange={ ( e ) => patch( { same_day_cutoff: e.target.value } ) }
						data-dk="booking-same-day-cutoff"
						sx={ { mt: 1.5, width: 320, display: 'block' } }
						InputLabelProps={ { shrink: true } }
						helperText={ __( 'After this time, guests can no longer book online for the same day, whatever time they want to come. Tomorrow and later stay open, and you can still add bookings for today yourself. Leave empty for no cut-off.' ) }
					/>
					<Typography sx={ { fontSize: 12, color: tokens.muted2, mt: 1.5 } }>
						{ tx( __( 'Bookable times follow your %1$s — set separate lunch & dinner services, closed days and holidays there and the widget updates automatically. First/Last booking above are only used as a fallback until you’ve set your Opening Hours.' ), <strong>{ __( 'Opening Hours' ) }</strong> ) }
					</Typography>
				</Card>

				{ /* ---- Capacity & deposits ---- */ }
				<Card sx={ { p: 2.5 } }>
					{ section( __( 'Capacity & deposits' ), __( 'Pace the kitchen and protect big tables against no-shows.' ) ) }
					<Stack direction="row" spacing={ 1.5 } flexWrap="wrap" useFlexGap>
						{ num( __( 'Covers / hour' ), 'covers_per_hour', 0, 1000, __( '0 = no limit' ) ) }
						{ num( __( 'Covers per arrival slot' ), 'covers_per_slot', 0, 1000, __( 'Guests arriving together, all bookings · 0 = off' ), 190 ) }
						{ cfg.covers_per_slot > 0 && num( __( 'Arrival slot (min)' ), 'cover_slot_mins', 5, 120, __( 'e.g. 15 = 19:00–19:14' ) ) }
						{ num( __( 'Suggest within (min)' ), 'suggest_window', 0, 360, __( 'Offer nearby free slots when full (0 = off)' ) ) }
						{ num( __( 'Deposit over (guests)' ), 'deposit_over', 0, 100, __( '0 = never' ) ) }
						{ num( __( 'Deposit / guest' ), 'deposit_amount', 0, 100000 ) }
					</Stack>
					<Typography sx={ { fontSize: 12, color: tokens.muted2, mt: 1.5 } }>
						{ __( 'Online bookings above either covers limit are offered another time or the waitlist. Deposit amounts are collected automatically once Stripe is connected in Integrations — until then the widget shows the deposit note and the booking is flagged.' ) }
					</Typography>
				</Card>

				{ /* ---- Questions, areas, blocks, reminders, change or cancel ---- */ }
				<BookingExtras cfg={ cfg } patch={ patch } />

				{ /* ---- Widget appearance ---- */ }
				<Card sx={ { p: 2.5 } }>
					{ section( __( 'Widget appearance' ), __( 'Make the booking form look like your restaurant, not like a plugin.' ) ) }
					<Stack direction={ { xs: 'column', md: 'row' } } spacing={ 3 }>
						<Box sx={ { flex: 1, minWidth: 260 } }>
							<Typography sx={ { fontSize: 12.5, fontWeight: 600, color: tokens.muted, mb: 1 } }>{ __( 'Accent colour' ) }</Typography>
							<Stack direction="row" spacing={ 1 } alignItems="center" flexWrap="wrap" useFlexGap>
								{ SWATCHES.map( ( c ) => (
									<Box
										key={ c }
										onClick={ () => patch( { widget_accent: c } ) }
										sx={ {
											width: 26,
											height: 26,
											borderRadius: '8px',
											bgcolor: c,
											cursor: 'pointer',
											outline: cfg.widget_accent === c ? `2px solid ${ tokens.ink }` : `1px solid ${ tokens.border2 }`, // wording-ignore
											outlineOffset: 2,
										} }
									/>
								) ) }
								<Box
									component="input"
									type="color"
									value={ cfg.widget_accent }
									onChange={ ( e ) => patch( { widget_accent: e.target.value } ) }
									sx={ { width: 34, height: 30, p: 0, border: `1px solid ${ tokens.border2 }`, borderRadius: '8px', bgcolor: 'transparent', cursor: 'pointer' } }
								/>
							</Stack>

							<Typography sx={ { fontSize: 12.5, fontWeight: 600, color: tokens.muted, mt: 2.5, mb: 0.5 } }>
								{ sprintf( __( 'Corner radius — %spx' ), cfg.widget_radius ) }
							</Typography>
							<Slider
								value={ cfg.widget_radius }
								onChange={ ( e, v ) => patch( { widget_radius: v } ) }
								min={ 0 }
								max={ 32 }
								size="small"
								sx={ { maxWidth: 260 } }
							/>

							<Stack direction="row" spacing={ 3 } sx={ { mt: 2 } } flexWrap="wrap" useFlexGap>
								<Box>
									<Typography sx={ { fontSize: 12.5, fontWeight: 600, color: tokens.muted, mb: 0.75 } }>{ __( 'Style' ) }</Typography>
									<ToggleButtonGroup
										exclusive
										size="small"
										value={ cfg.widget_style }
										onChange={ ( e, v ) => v && patch( { widget_style: v } ) }
									>
										<ToggleButton value="light">{ __( 'Light' ) }</ToggleButton>
										<ToggleButton value="dark">{ __( 'Dark' ) }</ToggleButton>
									</ToggleButtonGroup>
								</Box>
								<Box>
									<Typography sx={ { fontSize: 12.5, fontWeight: 600, color: tokens.muted, mb: 0.75 } }>{ __( 'Font' ) }</Typography>
									<ToggleButtonGroup
										exclusive
										size="small"
										value={ cfg.widget_font }
										onChange={ ( e, v ) => v && patch( { widget_font: v } ) }
									>
										<ToggleButton value="system">{ __( 'Clean (system)' ) }</ToggleButton>
										<ToggleButton value="inherit">{ __( 'Match my theme' ) }</ToggleButton>
									</ToggleButtonGroup>
								</Box>
							</Stack>

							<TextField
								label={ __( 'Intro text (above the form)' ) }
								size="small"
								fullWidth
								value={ cfg.intro }
								onChange={ ( e ) => patch( { intro: e.target.value } ) }
								placeholder={ __( 'We hold tables for 15 minutes — call for parties over 8.' ) }
								sx={ { mt: 2.5, maxWidth: 420 } }
							/>
						</Box>

						<WidgetPreview cfg={ cfg } />
					</Stack>

					<Stack direction="row" alignItems="center" spacing={ 1.5 } flexWrap="wrap" useFlexGap sx={ { mt: 2.5 } }>
						<Typography sx={ { fontSize: 13, color: tokens.muted } }>
							{ tx( __( 'Add the form to any page with the %1$s block, or this shortcode:' ), <strong>{ __( 'DineKit Booking Form' ) }</strong> ) }
						</Typography>
						<Chip
							label="[dinekit_booking]" // wording-ignore
							onClick={ copyShortcode }
							onDelete={ copyShortcode }
							deleteIcon={ <ContentCopyIcon /> }
							sx={ { fontFamily: 'monospace', fontWeight: 700, bgcolor: tokens.soft } }
						/>
					</Stack>
				</Card>

				{ /* ---- Notifications ---- */ }
				<Card sx={ { p: 2.5 } }>
					{ section( __( 'Notifications' ), __( 'Who hears about new bookings.' ) ) }
					<Stack direction="row" spacing={ 2 } alignItems="center" flexWrap="wrap" useFlexGap>
						{ onOff( __( 'Email notifications' ), 'emails_enabled' ) }
						<TextField
							label={ __( 'Notify email (staff)' ) }
							type="email"
							size="small"
							placeholder={ __( 'Defaults to site admin' ) }
							value={ cfg.notify_email }
							onChange={ ( e ) => patch( { notify_email: e.target.value } ) }
							sx={ { width: 260 } }
						/>
					</Stack>
				</Card>
			</Stack>

			<Snackbar
				open={ copied }
				autoHideDuration={ 1800 }
				onClose={ () => setCopied( false ) }
				message={ __( 'Shortcode copied' ) }
				anchorOrigin={ { vertical: 'bottom', horizontal: 'center' } }
			/>
		</Box>
	);
}

/**
 * Live mock of the public widget so branding changes are instant — mirrors the
 * markup/values that assets/css/booking.css renders on the real form.
 */
function WidgetPreview( { cfg } ) {
	const dark = cfg.widget_style === 'dark';
	const c = {
		surface: dark ? '#0f172a' : '#fff',
		ink: dark ? '#f1f5f9' : '#0f172a',
		muted: dark ? '#94a3b8' : '#64748b',
		border: dark ? '#334155' : '#e2e8f0',
		soft: dark ? '#1e293b' : '#f8fafc',
		green: dark ? '#4ade80' : '#16a34a',
	};
	const radius = cfg.widget_radius;
	const inner = Math.max( 0, radius - 6 );
	const field = ( label, value ) => (
		<Box sx={ { flex: 1, minWidth: 0 } }>
			<Typography sx={ { fontSize: 10.5, fontWeight: 600, color: c.muted, mb: 0.25 } }>{ label }</Typography>
			<Box sx={ { border: `1px solid ${ c.border }`, borderRadius: `${ inner }px`, px: 1, py: 0.75, fontSize: 12, color: c.ink, bgcolor: c.surface, whiteSpace: 'nowrap', overflow: 'hidden' } }>
				{ value }
			</Box>
		</Box>
	);

	return (
		<Box
			sx={ {
				width: 320,
				flexShrink: 0,
				alignSelf: 'flex-start',
				bgcolor: c.surface,
				border: `1px solid ${ c.border }`,
				borderRadius: `${ radius }px`,
				p: 2,
				boxShadow: tokens.shadowSm,
				fontFamily: cfg.widget_font === 'system' ? '-apple-system, "Segoe UI", Roboto, sans-serif' : 'inherit', // wording-ignore
			} }
		>
			<Typography sx={ { fontWeight: 800, fontSize: 16, color: c.ink, letterSpacing: '-0.02em' } }>{ __( 'Book a table' ) }</Typography>
			<Typography sx={ { fontSize: 11.5, color: c.muted, mb: 1.5 } }>
				{ cfg.intro || __( 'Live preview — this is how diners see it.' ) }
			</Typography>
			<Stack direction="row" spacing={ 1 } sx={ { mb: 1 } }>
				{ field( __( 'Date' ), 'Fri 10 Jul' ) }
				{ field( __( 'Time' ), '19:30' ) }
				{ field( __( 'Guests' ), __( '2 guests' ) ) }
			</Stack>
			<Typography sx={ { fontSize: 11.5, fontWeight: 700, color: c.green, mb: 1 } }>{ __( '✓ Available' ) }</Typography>
			<Stack direction="row" spacing={ 1 } sx={ { mb: 1.5 } }>
				{ field( __( 'Name' ), 'Alex Diner' ) }
				{ field( __( 'Email' ), 'alex@…' ) }
			</Stack>
			<Box
				sx={ {
					bgcolor: cfg.widget_accent,
					color: '#fff',
					textAlign: 'center',
					fontWeight: 700,
					fontSize: 13,
					py: 1,
					borderRadius: `${ inner }px`,
				} }
			>
				{ __( 'Book now' ) }
			</Box>
		</Box>
	);
}
