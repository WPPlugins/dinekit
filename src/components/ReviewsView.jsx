import React, { useEffect, useRef, useState } from 'react';
import {
	Box,
	Stack,
	Typography,
	TextField,
	Switch,
	Tooltip,
	Chip,
	CircularProgress,
	Alert,
} from '../ui';
import StarBorderIcon from '@mui/icons-material/StarBorder';
import { tokens } from '../theme';
import { api } from '../api/client';
import Page from './ui/Page';
import PageHeader from './ui/PageHeader';
import Card from './ui/Card';
import { __, tx } from '../lib/i18n';

// Reviews & retention settings. The compliant flow (ask everyone the same way,
// same public link for all, private feedback in parallel) is fixed by design —
// this screen only tunes destinations, messaging and the win-back offer.
export default function ReviewsView() {
	const [ cfg, setCfg ] = useState( null );
	const [ feedback, setFeedback ] = useState( [] );
	const [ saveState, setSaveState ] = useState( 'idle' );
	const debounce = useRef( null );

	useEffect( () => {
		api.getReviews().then( setCfg );
		api.getFeedback().then( ( f ) => setFeedback( f || [] ) ).catch( () => {} );
	}, [] );

	const patch = ( p ) => {
		const next = { ...cfg, ...p };
		setCfg( next );
		clearTimeout( debounce.current );
		setSaveState( 'saving' );
		debounce.current = setTimeout( () => {
			api.saveReviews( next ).then( () => setSaveState( 'saved' ) ).catch( () => setSaveState( 'error' ) );
		}, 500 );
	};

	if ( ! cfg ) {
		return (
			<Page>
				<Box sx={ { display: 'flex', justifyContent: 'center', py: 6 } }><CircularProgress size={ 24 } /></Box>
			</Page>
		);
	}

	const section = ( title, sub ) => (
		<Box sx={ { mb: 2 } }>
			<Typography sx={ { fontWeight: 650, fontSize: 15, color: tokens.ink } }>{ title }</Typography>
			{ sub && <Typography sx={ { fontSize: 12.5, color: tokens.muted, mt: 0.25 } }>{ sub }</Typography> }
		</Box>
	);

	const onOff = ( label, key, tip ) => (
		<Stack direction="row" alignItems="center" spacing={ 1 }>
			<Switch checked={ !! cfg[ key ] } onChange={ ( e ) => patch( { [ key ]: e.target.checked } ) } />
			{ tip ? (
				<Tooltip title={ tip }><Typography sx={ { fontSize: 14, fontWeight: 600 } }>{ label }</Typography></Tooltip>
			) : (
				<Typography sx={ { fontSize: 14, fontWeight: 600 } }>{ label }</Typography>
			) }
		</Stack>
	);

	return (
		<Page>
			{ /* Save feedback lives in the topbar pill only (no duplicates). */ }
			<PageHeader
				title={ __( 'Reviews & retention' ) }
				subtitle={ __( 'Turn happy visits into public reviews and repeat bookings — the honest, compliant way.' ) }
			/>

			<Alert severity="info" icon={ <StarBorderIcon /> } sx={ { mb: 2, '& .MuiAlert-message': { fontSize: 13 } } }>
				<strong>{ __( 'How this works (and stays legal).' ) }</strong>{ ' ' }
				{ tx( __( 'Every diner gets the %1$s message with the %1$s public-review link, plus a private feedback form. DineKit never sends only happy guests to Google or hides unhappy ones — that “review gating” is unlawful in the UK (DMCC/CMA), against Google’s policy and the US FTC rule. Poor private feedback simply alerts you to put it right; incentives are only ever for a return visit, never for a positive review.' ), <em>{ __( 'same' ) }</em> ) }
			</Alert>

			<Stack spacing={ 2 }>
				{ feedback.length > 0 && (
					<Card sx={ { p: 2.5 } }>
						{ section( __( 'Recent feedback' ), __( 'Private ratings diners have left. Low ones also email you an alert.' ) ) }
						<Stack spacing={ 1 }>
							{ feedback.slice( 0, 12 ).map( ( f ) => {
								const low = f.rating <= ( cfg.low_threshold || 3 );
								return (
									<Stack key={ f.id } direction="row" alignItems="center" spacing={ 1.5 } sx={ { bgcolor: tokens.soft, borderRadius: 2, p: 1.25 } }>
										<Box sx={ { width: 96, flexShrink: 0 } }>
											<Typography sx={ { fontSize: 15, color: low ? tokens.red : '#f59e0b', letterSpacing: '1px' } }>
												{ '★★★★★'.slice( 0, f.rating ) }<span style={ { color: tokens.border2 } }>{ '★★★★★'.slice( f.rating ) }</span>
											</Typography>
										</Box>
										<Box sx={ { flex: 1, minWidth: 0 } }>
											<Typography sx={ { fontWeight: 650, fontSize: 13.5, color: tokens.ink } } noWrap>
												{ f.name || __( 'Guest' ) }{ f.date ? ` · ${ f.date }` : '' }
											</Typography>
											{ f.comment && <Typography sx={ { fontSize: 13, color: tokens.muted } }>{ f.comment }</Typography> }
										</Box>
										{ low && <Chip label={ __( 'Needs follow-up' ) } size="small" sx={ { bgcolor: tokens.redSoft, color: tokens.red, fontWeight: 600 } } /> }
									</Stack>
								);
							} ) }
						</Stack>
					</Card>
				) }

				<Card sx={ { p: 2.5 } }>
					{ section( __( 'Post-visit review request' ), __( 'Ask for feedback a few hours after the visit.' ) ) }
					<Stack direction="row" spacing={ 3 } flexWrap="wrap" useFlexGap sx={ { mb: 1 } }>
						{ onOff( __( 'Send review requests' ), 'enabled' ) }
						{ onOff( __( 'Remind them what they ordered' ), 'jog_memory', __( 'Includes the dish(es) from their booking/order so feedback is specific.' ) ) }
					</Stack>
					{ /* The legal caveat belongs next to the switch that arms the
					     emails, not only in its own section further down. */ }
					<Typography sx={ { fontSize: 12, color: tokens.muted, mb: 2 } }>
						{ __( 'These go only to guests who booked with you and left an email — and your consent note (below) now shows on the booking form, so they know at the time. That’s the “soft opt-in” UK law expects.' ) }
					</Typography>
					<Stack direction="row" spacing={ 1.5 } flexWrap="wrap" useFlexGap>
						<TextField
							label={ __( 'Send after (hours)' ) }
							type="number"
							size="small"
							value={ cfg.delay_hours }
							onChange={ ( e ) => patch( { delay_hours: Math.max( 0, Math.min( 168, parseInt( e.target.value, 10 ) || 0 ) ) } ) }
							helperText={ __( 'A single meal is quick to judge — 2–3h works well' ) }
							sx={ { width: 170 } }
						/>
					</Stack>
					<TextField
						label={ __( 'Message to diners' ) }
						size="small"
						fullWidth
						multiline
						minRows={ 2 }
						value={ cfg.message }
						onChange={ ( e ) => patch( { message: e.target.value } ) }
						sx={ { mt: 1.5, maxWidth: 560 } }
					/>
				</Card>

				<Card sx={ { p: 2.5 } }>
					{ section( __( 'Public review destinations' ), __( 'Shown to everyone alongside the private feedback form.' ) ) }
					<Stack spacing={ 1.5 } sx={ { maxWidth: 560 } }>
						<TextField
							label={ __( 'Google review link' ) }
							size="small"
							fullWidth
							placeholder="https://g.page/r/…/review" // wording-ignore
							value={ cfg.google_url }
							onChange={ ( e ) => patch( { google_url: e.target.value } ) }
							helperText={ __( 'Your Google Business “write a review” link' ) }
						/>
						<TextField
							label={ __( 'TripAdvisor link (optional)' ) }
							size="small"
							fullWidth
							placeholder="https://www.tripadvisor.co.uk/…" // wording-ignore
							value={ cfg.tripadvisor_url }
							onChange={ ( e ) => patch( { tripadvisor_url: e.target.value } ) }
						/>
					</Stack>
				</Card>

				<Card sx={ { p: 2.5 } }>
					{ section( __( 'Recover unhappy visits' ), __( 'Catch problems privately and win the guest back.' ) ) }
					<Stack direction="row" spacing={ 1.5 } flexWrap="wrap" useFlexGap>
						<TextField
							label={ __( 'Alert me at or below' ) }
							type="number"
							size="small"
							value={ cfg.low_threshold }
							onChange={ ( e ) => patch( { low_threshold: Math.max( 1, Math.min( 5, parseInt( e.target.value, 10 ) || 1 ) ) } ) }
							helperText={ __( 'Stars (1–5) that trigger a manager alert' ) }
							sx={ { width: 170 } }
						/>
						<TextField
							label={ __( 'Alert email' ) }
							type="email"
							size="small"
							placeholder={ __( 'Defaults to site admin' ) }
							value={ cfg.notify_email }
							onChange={ ( e ) => patch( { notify_email: e.target.value } ) }
							sx={ { width: 260 } }
						/>
					</Stack>
					<TextField
						label={ __( 'Win-back offer (optional)' ) }
						size="small"
						fullWidth
						value={ cfg.offer }
						onChange={ ( e ) => patch( { offer: e.target.value } ) }
						placeholder={ __( 'e.g. A free dessert on your next visit' ) }
						helperText={ __( 'Offered for a RETURN VISIT only — never in exchange for a public review' ) }
						sx={ { mt: 1.5, maxWidth: 560 } }
					/>
				</Card>

				<Card sx={ { p: 2.5 } }>
					{ section( __( 'Consent & unsubscribe (UK GDPR / PECR)' ), __( 'Review requests count as marketing — send only with consent or a valid soft opt-in.' ) ) }
					<TextField
						label={ __( 'Consent note' ) }
						size="small"
						fullWidth
						multiline
						minRows={ 2 }
						value={ cfg.consent_note }
						onChange={ ( e ) => patch( { consent_note: e.target.value } ) }
						helperText={ __( 'Shown where diners give their details; every message also carries an unsubscribe link' ) }
						sx={ { maxWidth: 560 } }
					/>
				</Card>
			</Stack>
		</Page>
	);
}
