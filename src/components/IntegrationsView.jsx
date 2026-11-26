import React, { useEffect, useState } from 'react';
import {
	Box,
	Stack,
	Typography,
	TextField,
	Button,
	Switch,
	Chip,
	ToggleButton,
	ToggleButtonGroup,
	CircularProgress,
	Divider,
	Link,
} from '../ui';
import CreditCardIcon from '@mui/icons-material/CreditCard';
import ReceiptLongIcon from '@mui/icons-material/ReceiptLong';
import SupportAgentIcon from '@mui/icons-material/SupportAgent';
import OpenInNewIcon from '@mui/icons-material/OpenInNew';
import HowToVoteIcon from '@mui/icons-material/HowToVote';
import LockIcon from '@mui/icons-material/Lock';
import CheckCircleIcon from '@mui/icons-material/CheckCircle';
import { tokens } from '../theme';
import { api } from '../api/client';
import Page from './ui/Page';
import PageHeader from './ui/PageHeader';
import Card from './ui/Card';
import { __, _n, sprintf, tx } from '../lib/i18n';

// Decorative tints cycled across the coming-soon cards (categorical, not status).
const SOON_TINTS = [
	{ fg: tokens.violet, bg: tokens.violetSoft },
	{ fg: tokens.sky, bg: tokens.skySoft },
	{ fg: tokens.amber, bg: tokens.amberSoft },
	{ fg: tokens.accent, bg: tokens.accentSoft },
];

// Accounting integrations on the roadmap — bring-your-own-account, later.
const SOON = [
	{ key: 'xero', name: 'Xero', desc: __( 'Sync bookings & takings into your accounts.' ) }, // wording-ignore
	{ key: 'sage', name: 'Sage', desc: __( 'Push payments through to Sage automatically.' ) }, // wording-ignore
	{ key: 'quickbooks', name: 'QuickBooks', desc: __( 'Reconcile deposits & prepayments.' ) }, // wording-ignore
];

// Local / dev sites: Stripe can't reach this address, so card payments are
// never confirmed (orders sit on "Awaiting payment"). The Stripe CLI can
// forward webhooks to this computer — explain how, and take the signing
// secret it prints. Open by default until a secret is saved for this mode.
function LocalWebhookHelp( { mode, url, webhookSet, onSaved } ) {
	const [ open, setOpen ] = useState( ! webhookSet );
	const [ whsec, setWhsec ] = useState( '' );
	const [ state, setState ] = useState( '' ); // '', 'saving', 'saved', error text
	const [ copied, setCopied ] = useState( false );
	const cmd = `stripe listen --forward-to ${ url }`;
	const ok = /^whsec_[A-Za-z0-9]+$/.test( whsec );
	const bad = whsec.length > 3 && ! ok;

	const copy = () => {
		if ( navigator.clipboard ) {
			navigator.clipboard.writeText( cmd ).then( () => {
				setCopied( true );
				setTimeout( () => setCopied( false ), 2000 );
			} ).catch( () => {} );
		}
	};
	const save = () => {
		setState( 'saving' );
		const key = 'live' === mode ? 'liveWebhookSecret' : 'testWebhookSecret';
		api.saveIntegrations( { stripe: { [ key ]: whsec } } )
			.then( ( res ) => {
				onSaved( res );
				setWhsec( '' );
				setState( 'saved' );
			} )
			.catch( ( e ) => setState( e.message || __( 'Could not save the secret.' ) ) );
	};
	const step = ( n ) => (
		<Box sx={ { width: 20, height: 20, borderRadius: '50%', bgcolor: tokens.accent, color: '#fff', fontSize: 11, fontWeight: 800, display: 'flex', alignItems: 'center', justifyContent: 'center', flexShrink: 0, mt: 0.1 } }>{ n }</Box>
	);
	const code = { fontFamily: 'ui-monospace, Menlo, Consolas, monospace', fontSize: 12.5, bgcolor: tokens.soft, px: 0.75, py: 0.25, borderRadius: 1 };

	return (
		<Box sx={ { mt: 0.5 } }>
			<Typography sx={ { fontSize: 12.5, color: tokens.muted2 } }>
				{ sprintf( __( 'Stripe can’t reach this address (%s), so the automatic set-up works on your live site only.' ), url ) }{ ' ' }
				<Box
					component="button"
					type="button"
					onClick={ () => setOpen( ( o ) => ! o ) }
					aria-expanded={ open }
					sx={ { background: 'none', border: 0, p: 0, cursor: 'pointer', color: tokens.accent, fontWeight: 600, fontSize: 12.5, textDecoration: 'underline' } }
				>
					{ open ? __( 'Hide instructions' ) : __( 'Testing on your own computer?' ) }
				</Box>
			</Typography>
			{ open && (
				<Box sx={ { mt: 1, p: 1.75, borderRadius: 2, border: `1px solid ${ tokens.border }` } }>
					<Typography sx={ { fontSize: 13, color: tokens.ink2, mb: 1.5 } }>
						{ __( 'On a site running on your own computer, Stripe can’t send payment confirmations to it, so test card orders stay on “Awaiting payment”. The free Stripe CLI fixes that by passing them on while you test.' ) }
					</Typography>
					<Stack spacing={ 1.5 }>
						<Stack direction="row" spacing={ 1.25 }>
							{ step( 1 ) }
							<Typography sx={ { fontSize: 13, color: tokens.ink2 } }>
								{ tx(
									__( 'Install the %1$s, then run %2$s once.' ),
									// wording-ignore-next-line
									<a href="https://docs.stripe.com/stripe-cli" target="_blank" rel="noopener noreferrer">Stripe CLI</a>,
									<Box component="span" sx={ code }>stripe login</Box> // wording-ignore
								) }
							</Typography>
						</Stack>
						<Stack direction="row" spacing={ 1.25 }>
							{ step( 2 ) }
							<Box sx={ { flex: 1, minWidth: 0 } }>
								<Typography sx={ { fontSize: 13, color: tokens.ink2, mb: 0.75 } }>
									{ __( 'Run this and leave the window open while you test:' ) }
								</Typography>
								<Stack direction="row" spacing={ 1 } alignItems="center">
									<Box sx={ { ...code, flex: 1, minWidth: 0, overflowX: 'auto', whiteSpace: 'nowrap', py: 0.75 } }>{ cmd }</Box>
									<Button size="small" variant="outlined" onClick={ copy }>{ copied ? __( 'Copied' ) : __( 'Copy' ) }</Button>
								</Stack>
								<Typography sx={ { fontSize: 12, color: tokens.muted2, mt: 0.5 } }>
									{ tx(
										__( 'If your local site uses https with its own certificate, add %s.' ),
										<Box component="span" sx={ code }>--skip-verify</Box> // wording-ignore
									) }
								</Typography>
							</Box>
						</Stack>
						<Stack direction="row" spacing={ 1.25 }>
							{ step( 3 ) }
							<Box sx={ { flex: 1, minWidth: 0 } }>
								<Typography sx={ { fontSize: 13, color: tokens.ink2, mb: 0.75 } }>
									{ tx(
										__( 'It prints a webhook signing secret starting %s.' ),
										<Box component="span" sx={ code }>whsec_</Box> // wording-ignore
									) }{ ' ' }
									{ 'live' === mode
										? __( 'Paste it here (live mode). It stays the same each time you run the command on this computer.' )
										: __( 'Paste it here (test mode). It stays the same each time you run the command on this computer.' ) }
								</Typography>
								<Stack direction="row" spacing={ 1 } alignItems="flex-start">
									<TextField
										size="small"
										type="password"
										placeholder={ webhookSet ? __( '•••••••• (saved — paste a new one to replace)' ) : 'whsec_…' } // wording-ignore
										value={ whsec }
										onChange={ ( e ) => { setWhsec( e.target.value.trim() ); setState( '' ); } }
										error={ bad }
										helperText={ bad ? __( 'That doesn’t look like a signing secret (should start whsec_).' ) : ' ' }
										fullWidth
									/>
									<Button variant="contained" onClick={ save } disabled={ ! ok || 'saving' === state }>
										{ 'saving' === state ? __( 'Saving…' ) : __( 'Save' ) }
									</Button>
								</Stack>
								{ 'saved' === state && (
									<Typography sx={ { fontSize: 13, color: tokens.green, fontWeight: 600 } }>
										✓ { __( 'Saved. Place a test order with card 4242 4242 4242 4242 and it will be confirmed.' ) }
									</Typography>
								) }
								{ state && ! [ 'saving', 'saved' ].includes( state ) && (
									<Typography sx={ { fontSize: 13, color: tokens.red, fontWeight: 600 } }>✗ { state }</Typography>
								) }
							</Box>
						</Stack>
					</Stack>
				</Box>
			) }
		</Box>
	);
}

export default function IntegrationsView() {
	const [ loading, setLoading ] = useState( true );
	const [ data, setData ] = useState( null );
	const [ form, setForm ] = useState( { enabled: false, mode: 'test', testPublishable: '', livePublishable: '' } );
	const [ secret, setSecret ] = useState( { test: '', live: '' } );
	const [ saveState, setSaveState ] = useState( 'idle' );
	const [ test, setTest ] = useState( null );
	const [ testing, setTesting ] = useState( false );
	const [ hook, setHook ] = useState( null );
	const [ hooking, setHooking ] = useState( false );
	const [ connecting, setConnecting ] = useState( '' ); // '', 'saving', 'testing', 'webhook'
	const [ connectDone, setConnectDone ] = useState( false );

	// One-click connect: save keys → test → auto-register webhook + wallets.
	const connect = async () => {
		setConnectDone( false );
		setTest( null );
		setHook( null );
		const payload = {
			stripe: {
				enabled: true,
				mode: form.mode,
				testPublishable: form.testPublishable,
				livePublishable: form.livePublishable,
			},
		};
		if ( secret.test ) {
			payload.stripe.testSecret = secret.test;
		}
		if ( secret.live ) {
			payload.stripe.liveSecret = secret.live;
		}
		try {
			setConnecting( 'saving' );
			const saved = await api.saveIntegrations( payload );
			setData( saved );
			setSecret( { test: '', live: '' } );
			set( { enabled: true } );

			setConnecting( 'testing' );
			const t = await api.testStripe();
			setTest( t );

			if ( t && t.valid && saved.stripe.webhookable ) {
				setConnecting( 'webhook' );
				const h = await api.registerStripeWebhook();
				setHook( h );
				if ( h.settings ) {
					setData( h.settings );
				}
			}
			setConnectDone( true );
		} catch ( e ) {
			setTest( { valid: false, error: ( e && e.message ) || __( 'Could not connect.' ) } );
		} finally {
			setConnecting( '' );
		}
	};

	const setupWebhook = () => {
		setHooking( true );
		setHook( null );
		api.registerStripeWebhook()
			.then( ( res ) => {
				setHook( res );
				if ( res.settings ) {
					setData( res.settings );
				}
			} )
			.catch( () => setHook( { ok: false, error: __( 'Could not reach the server.' ) } ) )
			.finally( () => setHooking( false ) );
	};

	const runTest = () => {
		setTesting( true );
		setTest( null );
		api.testStripe()
			.then( setTest )
			.catch( () => setTest( { valid: false, error: __( 'Could not reach the server.' ) } ) )
			.finally( () => setTesting( false ) );
	};

	useEffect( () => {
		api.getIntegrations()
			.then( ( res ) => {
				setData( res );
				setForm( {
					enabled: res.stripe.enabled,
					mode: res.stripe.mode,
					testPublishable: res.stripe.testPublishable,
					livePublishable: res.stripe.livePublishable,
				} );
			} )
			.finally( () => setLoading( false ) );
	}, [] );

	const set = ( patch ) => setForm( ( f ) => ( { ...f, ...patch } ) );

	// Persist Stripe settings. Accepts an override so the enable toggle can save
	// its new value immediately (state updates are async), instead of silently
	// dropping the change until the user remembers to hit "Save Stripe keys".
	const persist = ( overrides = {} ) => {
		const next = { ...form, ...overrides };
		setForm( next );
		setSaveState( 'saving' );
		const payload = {
			stripe: {
				enabled: next.enabled,
				mode: next.mode,
				testPublishable: next.testPublishable,
				livePublishable: next.livePublishable,
			},
		};
		if ( secret.test ) {
			payload.stripe.testSecret = secret.test;
		}
		if ( secret.live ) {
			payload.stripe.liveSecret = secret.live;
		}
		api.saveIntegrations( payload )
			.then( ( res ) => {
				setData( res );
				setSecret( { test: '', live: '' } );
				setSaveState( 'saved' );
				setTimeout( () => setSaveState( 'idle' ), 2000 );
			} )
			.catch( () => setSaveState( 'error' ) );
	};

	if ( loading ) {
		return (
			<Box sx={ { display: 'flex', justifyContent: 'center', mt: 8 } }>
				<CircularProgress />
			</Box>
		);
	}

	const mode = form.mode;
	const pkKey = mode === 'live' ? 'livePublishable' : 'testPublishable';
	const secretSet = mode === 'live' ? data.stripe.liveSecretSet : data.stripe.testSecretSet;
	const webhookSet = mode === 'live' ? data.stripe.liveWebhookSet : data.stripe.testWebhookSet;
	const webhookable = !! data.stripe.webhookable;

	// Deep-link straight to the right Stripe API-keys page + validate as they paste.
	const keysUrl = mode === 'live' ? 'https://dashboard.stripe.com/apikeys' : 'https://dashboard.stripe.com/test/apikeys';
	const pkVal = form[ pkKey ] || '';
	const pkOk = new RegExp( '^pk_' + ( mode === 'live' ? 'live' : 'test' ) + '_' ).test( pkVal );
	const pkBad = pkVal.length > 3 && ! pkOk;
	const skVal = secret[ mode ] || '';
	const skOk = /^(sk|rk)_(test|live)_/.test( skVal );
	const skBad = skVal.length > 3 && ! skOk;
	const okTick = <CheckCircleIcon sx={ { fontSize: 18, color: tokens.green } } />;
	const canConnect = ( pkOk || ( secretSet && '' === pkVal ) ) && ! skBad && '' === connecting;

	return (
		<Page>
			<PageHeader
				title={ __( 'Integrations' ) }
				subtitle={ __( 'Connect the tools you already use. You bring your own accounts and keys — DineKit takes no cut and never sits between you and your money.' ) }
			/>

			{ /* Stripe */ }
			<Card>
				<Stack direction="row" alignItems="center" spacing={ 1.5 } sx={ { mb: 0.5 } }>
					<CreditCardIcon sx={ { color: tokens.accent } } />
					<Box sx={ { flex: 1 } }>
						{ /* wording-ignore-next-line */ }
						<Typography sx={ { fontWeight: 650, fontSize: 15, color: tokens.ink } }>Stripe</Typography>
						<Typography sx={ { fontSize: 13, color: tokens.muted } }>
							{ __( 'Take booking deposits & event prepayments — straight into your own Stripe account, 0% commission.' ) }
						</Typography>
					</Box>
					<Chip
						label={ __( 'You keep 100%' ) }
						size="small"
						sx={ { bgcolor: tokens.greenSoft, color: tokens.green, fontWeight: 600 } }
					/>
				</Stack>

				<Divider sx={ { my: 2 } } />

				<Stack direction="row" alignItems="center" justifyContent="space-between" sx={ { mb: 2 } }>
					<Stack direction="row" alignItems="center" spacing={ 1 }>
						<Switch checked={ form.enabled } onChange={ ( e ) => persist( { enabled: e.target.checked } ) } />
						<Typography sx={ { fontSize: 14, fontWeight: 600 } }>
							{ form.enabled ? __( 'Stripe enabled' ) : __( 'Stripe off' ) }
						</Typography>
					</Stack>
					<ToggleButtonGroup
						size="small"
						exclusive
						value={ mode }
						onChange={ ( e, v ) => v && set( { mode: v } ) }
					>
						<ToggleButton value="test">{ __( 'Test' ) }</ToggleButton>
						<ToggleButton value="live">{ __( 'Live mode' ) }</ToggleButton>
					</ToggleButtonGroup>
				</Stack>

				{ /* Step 1 — deep-link straight to the correct (test/live) keys page. */ }
				<Box sx={ { display: 'flex', alignItems: 'center', gap: 1.5, p: 1.5, mb: 1.5, borderRadius: 2, bgcolor: tokens.soft } }>
					<Box sx={ { width: 22, height: 22, borderRadius: '50%', bgcolor: tokens.accent, color: '#fff', fontSize: 12, fontWeight: 800, display: 'flex', alignItems: 'center', justifyContent: 'center', flexShrink: 0 } }>1</Box>
					<Typography sx={ { fontSize: 13, color: tokens.ink2, flex: 1 } }>
						{ mode === 'live'
							? __( 'Open your Stripe live keys, then copy the Publishable + Secret key below.' )
							: __( 'Open your Stripe test keys, then copy the Publishable + Secret key below.' ) }
					</Typography>
					<Button size="small" variant="outlined" endIcon={ <OpenInNewIcon sx={ { fontSize: 14 } } /> } href={ keysUrl } target="_blank" rel="noopener">
						{ __( 'Open Stripe keys' ) }
					</Button>
				</Box>

				{ /* Step 2 — paste keys (validated as you type). */ }
				<Stack spacing={ 1.5 }>
					<TextField
						label={ mode === 'live' ? __( 'Live publishable key' ) : __( 'Test publishable key' ) }
						placeholder={ mode === 'live' ? 'pk_live_…' : 'pk_test_…' } // wording-ignore
						value={ form[ pkKey ] }
						onChange={ ( e ) => set( { [ pkKey ]: e.target.value.trim() } ) }
						error={ pkBad }
						helperText={ pkBad ? sprintf( __( 'That doesn’t look like a %1$s publishable key (should start pk_%1$s_).' ), mode ) : ' ' }
						InputProps={ pkOk ? { endAdornment: okTick } : undefined }
						fullWidth
					/>
					<TextField
						label={ mode === 'live' ? __( 'Live secret key' ) : __( 'Test secret key' ) }
						type="password"
						placeholder={ secretSet ? __( '•••••••••••• (saved — leave blank to keep)' ) : ( mode === 'live' ? 'sk_live_…' : 'sk_test_…' ) } // wording-ignore
						value={ secret[ mode ] }
						onChange={ ( e ) => setSecret( ( s ) => ( { ...s, [ mode ]: e.target.value.trim() } ) ) }
						error={ skBad }
						fullWidth
						InputProps={ {
							startAdornment: <LockIcon sx={ { fontSize: 16, color: tokens.muted2, mr: 1 } } />,
							endAdornment: skOk ? okTick : undefined,
						} }
						helperText={
							skBad
								? __( 'That doesn’t look like a Stripe secret key (should start sk_ or rk_).' )
								: secretSet
									? __( 'A secret key is stored securely and never shown again.' )
									: __( 'Your secret key is stored on your site (encrypted) and never sent to us.' )
						}
					/>
				</Stack>

				{ /* Step 3 — one click: save + test + auto-register webhook & wallets. */ }
				<Stack direction="row" alignItems="center" spacing={ 2 } sx={ { mt: 1.5 } }>
					<Button variant="contained" onClick={ connect } disabled={ ! canConnect } startIcon={ connecting ? <CircularProgress size={ 16 } color="inherit" /> : <CreditCardIcon /> }>
						{ 'saving' === connecting ? __( 'Saving keys…' ) : 'testing' === connecting ? __( 'Testing…' ) : 'webhook' === connecting ? __( 'Finishing…' ) : __( 'Connect Stripe' ) }
					</Button>
					<Button variant="text" onClick={ runTest } disabled={ testing || !! connecting }>
						{ testing ? __( 'Testing…' ) : __( 'Test connection' ) }
					</Button>
					<Box sx={ { flex: 1 } } />
				</Stack>

				{ test && (
					<Box sx={ { mt: 1.5, p: 1.5, borderRadius: 2, bgcolor: test.valid ? tokens.greenSoft : tokens.redSoft } }>
						{ test.valid ? (
							<Typography sx={ { fontSize: 13, color: tokens.green, fontWeight: 600 } }>
								✓ { test.account
									? sprintf( __( 'Connected to %1$s · %2$s mode' ), test.account, test.mode )
									: sprintf( __( 'Connected · %s mode' ), test.mode ) }
								{ ' · ' }{ test.chargesEnabled ? __( 'charges enabled' ) : __( 'charges not enabled yet' ) }
								{ test.modeMismatch ? ' — ' + __( 'note: this key’s mode differs from your selected mode' ) : '' }
							</Typography>
						) : (
							<Typography sx={ { fontSize: 13, color: tokens.red, fontWeight: 600 } }>
								✗ { test.error || __( 'Connection failed.' ) }
							</Typography>
						) }
					</Box>
				) }

				<Divider sx={ { my: 2 } } />

				{ /* Webhook — auto-registered so fulfilment is reliable even if the diner closes the tab. */ }
				<Stack direction="row" alignItems="center" spacing={ 1.5 } sx={ { mb: 1 } }>
					<Box sx={ { flex: 1 } }>
						<Stack direction="row" alignItems="center" spacing={ 1 }>
							<Typography sx={ { fontWeight: 650, fontSize: 14, color: tokens.ink } }>{ __( 'Payment webhook' ) }</Typography>
							<Chip
								label={ webhookSet ? __( 'Set up' ) : __( 'Not set up' ) }
								size="small"
								sx={ {
									bgcolor: webhookSet ? tokens.greenSoft : tokens.soft,
									color: webhookSet ? tokens.green : tokens.muted,
									fontWeight: 600,
								} }
							/>
						</Stack>
						<Typography sx={ { fontSize: 12.5, color: tokens.muted, mt: 0.25 } }>
							{ __( 'Confirms payments even if the diner closes the tab. DineKit creates it in your Stripe account for you — no copy-pasting a signing secret.' ) }
						</Typography>
					</Box>
					<Button
						variant="outlined"
						onClick={ setupWebhook }
						disabled={ hooking || ! webhookable }
					>
						{ hooking ? __( 'Setting up…' ) : webhookSet ? __( 'Refresh webhook' ) : __( 'Set up automatically' ) }
					</Button>
				</Stack>

				{ ! webhookable && (
					<LocalWebhookHelp
						mode={ mode }
						url={ data.stripe.webhookUrl }
						webhookSet={ webhookSet }
						onSaved={ setData }
					/>
				) }

				{ hook && (
					<Box sx={ { mt: 1, p: 1.5, borderRadius: 2, bgcolor: hook.ok ? tokens.greenSoft : tokens.redSoft } }>
						<Typography sx={ { fontSize: 13, fontWeight: 600, color: hook.ok ? tokens.green : tokens.red } }>
							{ hook.ok
								? '✓ ' + sprintf( __( 'Webhook ready (%1$s mode) — listening for payments at %2$s' ), hook.mode, hook.url )
								: '✗ ' + ( hook.error || __( 'Could not set up the webhook.' ) ) }
						</Typography>
						{ hook.ok && hook.wallets && hook.wallets.ok && (
							<Typography sx={ { fontSize: 13, fontWeight: 600, color: tokens.green, mt: 0.5 } }>
								{ '✓ ' + sprintf(
									__( 'Apple Pay %1$s · Google Pay %2$s on %3$s — wallet buttons appear at checkout on supported devices.' ),
									hook.wallets.apple || __( 'registered' ),
									hook.wallets.google || __( 'registered' ),
									hook.wallets.domain
								) }
							</Typography>
						) }
					</Box>
				) }
			</Card>

			<SmsCard />
			<WebhooksCard />

			{ /* Coming soon: third-party integrations */ }
			<Typography variant="subtitle2" sx={ { color: tokens.ink2, mt: 4, mb: 1.5 } }>
				{ __( 'Third-party integrations' ) }
				<Typography component="span" sx={ { color: tokens.muted2, fontWeight: 600, ml: 1 } }>
					{ __( 'on the roadmap — tell us which to build first' ) }
				</Typography>
			</Typography>
			<Box sx={ { display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(280px, 1fr))', gap: 1.5 } }>
				{ SOON.map( ( item, i ) => {
					const tint = SOON_TINTS[ i % SOON_TINTS.length ];
					return (
						<Card key={ item.key } sx={ { p: 2 } }>
							<Stack direction="row" alignItems="center" spacing={ 1.25 } sx={ { mb: 0.75 } }>
								<Box
									sx={ {
										width: 36,
										height: 36,
										borderRadius: '8px',
										bgcolor: tint.bg,
										color: tint.fg,
										display: 'flex',
										alignItems: 'center',
										justifyContent: 'center',
										flexShrink: 0,
									} }
								>
									<ReceiptLongIcon sx={ { fontSize: 20 } } />
								</Box>
								<Typography sx={ { fontWeight: 650, fontSize: 15, color: tokens.ink, flex: 1 } }>{ item.name }</Typography>
								<Chip label={ __( 'Coming soon' ) } size="small" sx={ { bgcolor: tokens.soft, color: tokens.muted, fontWeight: 600 } } />
							</Stack>
							<Typography sx={ { fontSize: 13, color: tokens.muted, mb: 1.5 } }>{ item.desc }</Typography>
							<Button
								size="small"
								variant="outlined"
								startIcon={ <HowToVoteIcon /> }
								href="#/support"
							>
								{ __( 'Ask for this' ) }
							</Button>
						</Card>
					);
				} ) }
			</Box>

			{ /* Support */ }
			<Box sx={ { bgcolor: tokens.ink, color: '#fff', borderRadius: '12px', p: 2.5, mt: 4 } }>
				<Stack direction={ { xs: 'column', sm: 'row' } } spacing={ 2 } alignItems={ { sm: 'center' } }>
					<SupportAgentIcon sx={ { fontSize: 32, color: tokens.accent } } />
					<Box sx={ { flex: 1 } }>
						<Typography sx={ { fontWeight: 800, fontSize: 16 } }>{ __( 'Need a hand?' ) }</Typography>
						<Typography sx={ { fontSize: 13, color: tokens.muted2 } }>
							{ __( 'Message the DineKit team directly from your dashboard — free, no account needed. Replies land right here and in your inbox.' ) }
						</Typography>
					</Box>
					<Button
						variant="contained"
						href="#/support"
						sx={ { bgcolor: tokens.accent, '&:hover': { bgcolor: tokens.accentDark }, flexShrink: 0 } }
					>
						{ __( 'Get support' ) }
					</Button>
				</Stack>
			</Box>

			<Typography sx={ { fontSize: 12, color: tokens.muted2, mt: 2, textAlign: 'center' } }>
				{ __( 'DineKit never phones home. Keys stay on your site; support messages and votes leave your site only when you press send.' ) }
			</Typography>
		</Page>
	);
}

// ---- SMS via the venue's own Twilio account (BYO — no middleman, no markup).
// Webhooks: one web address of the restaurant's own system that hears about
// every payment, refund, void and correction, and (when ticked) bookings and
// orders (see includes/webhooks.php).
const WEBHOOK_TOPICS = [
	{ key: 'payments', label: __( 'Payments' ), hint: __( 'Every payment, refund, removed payment and payment-method change.' ) },
	{ key: 'bookings', label: __( 'Bookings' ), hint: __( 'A new booking, and each change of its status (confirmed, seated, cancelled and so on).' ) },
	{ key: 'orders', label: __( 'Orders' ), hint: __( 'A new order, and each change of its status (accepted, ready, completed, cancelled and so on).' ) },
];

function WebhooksCard() {
	const [ cfg, setCfg ] = useState( null );
	const [ url, setUrl ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ msg, setMsg ] = useState( null ); // { ok, text }
	const [ showSecret, setShowSecret ] = useState( false );

	useEffect( () => {
		api.getWebhooks().then( ( d ) => {
			setCfg( d );
			setUrl( d.url || '' );
		} ).catch( () => setCfg( null ) );
	}, [] );
	if ( ! cfg ) {
		return null;
	}
	const run = ( p, okText ) => {
		setBusy( true );
		setMsg( null );
		return p.then( ( d ) => {
			setCfg( d );
			setUrl( d.url || '' );
			if ( okText ) {
				setMsg( { ok: d.ok !== false, text: d.ok === false ? __( 'Your system did not answer with a success code. See the latest delivery below.' ) : okText } );
			}
		} ).catch( ( e ) => setMsg( { ok: false, text: e.message } ) ).finally( () => setBusy( false ) );
	};
	const dirty = url.trim() !== ( cfg.url || '' );
	const fmtTime = ( iso ) => {
		const d = new Date( iso );
		return isNaN( d ) ? iso : d.toLocaleString();
	};

	return (
		<Card sx={ { p: 2.5, mt: 2 } } data-dk="webhooks-card">
			<Stack direction="row" alignItems="center" spacing={ 1.25 } sx={ { mb: 0.5 } }>
				<Typography sx={ { fontWeight: 700, fontSize: 16 } }>{ __( 'Webhooks' ) }</Typography>
				{ cfg.url ? (
					<Chip icon={ <CheckCircleIcon sx={ { fontSize: 15 } } /> } label={ __( 'On' ) } size="small" sx={ { bgcolor: tokens.greenSoft, color: tokens.green, fontWeight: 700 } } />
				) : (
					<Chip label={ __( 'Off' ) } size="small" sx={ { bgcolor: tokens.soft, color: tokens.muted, fontWeight: 600 } } />
				) }
			</Stack>
			<Typography sx={ { fontSize: 13, color: tokens.muted, mb: 2 } }>
				{ __( 'For your accountant’s or developer’s system. DineKit tells this web address about payments the moment they happen, signed with your secret, and about bookings and orders too if you tick them. Leave it empty if you don’t need it.' ) }
			</Typography>
			<Stack direction={ { xs: 'column', sm: 'row' } } spacing={ 1 } alignItems={ { sm: 'center' } }>
				<TextField
					size="small"
					placeholder="https://" // wording-ignore
					value={ url }
					onChange={ ( e ) => setUrl( e.target.value ) }
					sx={ { flex: 1, maxWidth: 480 } }
					inputProps={ { 'aria-label': __( 'Webhook web address' ), 'data-dk': 'webhook-url' } }
				/>
				<Button variant="contained" size="small" disabled={ busy || ! dirty } onClick={ () => run( api.saveWebhooks( { url: url.trim() } ), url.trim() ? __( 'Saved. DineKit will send here from now on.' ) : __( 'Saved. Webhooks are off.' ) ) } data-dk="webhook-save">
					{ __( 'Save' ) }
				</Button>
				{ cfg.url && (
					<Button size="small" disabled={ busy || dirty } onClick={ () => run( api.testWebhook(), __( 'Test delivered. Your system answered with a success code.' ) ) } data-dk="webhook-test">
						{ __( 'Send test' ) }
					</Button>
				) }
			</Stack>
			{ msg && (
				<Typography sx={ { fontSize: 13, mt: 1, color: msg.ok ? tokens.green : tokens.red } } role="status">{ msg.text }</Typography>
			) }
			{ cfg.url && (
				<Box sx={ { mt: 2 } } data-dk="webhook-topics">
					<Typography sx={ { fontSize: 12.5, fontWeight: 650, mb: 0.5 } }>{ __( 'What to send' ) }</Typography>
					{ WEBHOOK_TOPICS.map( ( tp ) => {
						const on = ( cfg.topics || [] ).includes( tp.key );
						return (
							<Box key={ tp.key } component="label" sx={ { display: 'flex', alignItems: 'flex-start', gap: 1, py: 0.4, cursor: 'pointer', fontSize: 13 } }>
								<Box
									component="input"
									type="checkbox"
									checked={ on }
									disabled={ busy }
									data-dk={ 'webhook-topic-' + tp.key }
									onChange={ () => run( api.saveWebhooks( { topics: on ? ( cfg.topics || [] ).filter( ( k ) => k !== tp.key ) : [ ...( cfg.topics || [] ), tp.key ] } ), __( 'Saved.' ) ) }
									sx={ { mt: '3px' } }
								/>
								<Box>
									<Box component="span" sx={ { fontWeight: 600 } }>{ tp.label }</Box>
									<Box component="span" sx={ { color: tokens.muted } }>{ ' · ' + tp.hint }</Box>
								</Box>
							</Box>
						);
					} ) }
				</Box>
			) }
			{ cfg.url && (
				<Box sx={ { mt: 2 } }>
					<Typography sx={ { fontSize: 12.5, fontWeight: 650, mb: 0.5 } }>{ __( 'Signing secret' ) }</Typography>
					<Stack direction="row" spacing={ 1 } alignItems="center" flexWrap="wrap" useFlexGap>
						<Box component="code" sx={ { fontSize: 12.5, bgcolor: tokens.soft, px: 1, py: 0.5, borderRadius: 1, wordBreak: 'break-all' } } data-dk="webhook-secret">
							{ showSecret ? cfg.secret : '••••••••••••••••' }
						</Box>
						<Button size="small" onClick={ () => setShowSecret( ! showSecret ) }>{ showSecret ? __( 'Hide' ) : __( 'Show' ) }</Button>
						<Button size="small" disabled={ busy } onClick={ () => run( api.saveWebhooks( { regenerate: true } ), __( 'New secret made. Update your system with it.' ) ) }>{ __( 'Make a new secret' ) }</Button>
					</Stack>
					<Typography sx={ { fontSize: 12, color: tokens.muted, mt: 0.75 } }>
						{ __( 'Each delivery carries an X-DineKit-Signature header: t={time},v1={signature}, where {signature} is the HMAC-SHA256 of “{time}.{body}” made with your secret. Failed deliveries are retried after 5 minutes, 30 minutes, 2 hours and 6 hours, then listed here to send again. Anything missed can be caught up from the payments API (GET /wp-json/dinekit/v1/payments?after={last id}).' ) }
					</Typography>
					{ ( cfg.log || [] ).length > 0 && (
						<Box sx={ { mt: 1.5 } } data-dk="webhook-log">
							<Typography sx={ { fontSize: 12.5, fontWeight: 650, mb: 0.5 } }>{ __( 'Latest deliveries' ) }</Typography>
							{ cfg.log.slice( 0, 8 ).map( ( r, i ) => (
								<Stack key={ i } direction="row" spacing={ 1 } sx={ { fontSize: 12.5, py: 0.25 } } alignItems="center">
									<Box sx={ { width: 8, height: 8, borderRadius: '50%', flexShrink: 0, bgcolor: r.ok ? tokens.green : tokens.red } } />
									<Box sx={ { minWidth: 140 } }>{ fmtTime( r.at ) }</Box>
									<Box sx={ { minWidth: 130 } }>{ r.event }{ r.payment ? ` #${ r.payment }` : '' }</Box>
									<Box sx={ { color: tokens.muted } }>
										{ r.ok ? sprintf( __( 'Delivered (%d)' ), r.code ) : ( r.code ? sprintf( __( 'Failed (%d)' ), r.code ) : sprintf( __( 'Failed: %s' ), r.error || __( 'no answer' ) ) ) }
										{ r.retry_at ? ' · ' + sprintf( __( 'retrying %s' ), fmtTime( r.retry_at ) ) : '' }
										{ r.gave_up ? ' · ' + __( 'gave up' ) : '' }
									</Box>
								</Stack>
							) ) }
						</Box>
					) }
					{ ( cfg.failed || [] ).length > 0 && (
						<Box sx={ { mt: 1.5, p: 1.5, borderRadius: '10px', bgcolor: tokens.redSoft } } data-dk="webhook-failed">
							<Stack direction="row" alignItems="center" spacing={ 1 } flexWrap="wrap" useFlexGap sx={ { mb: 0.75 } }>
								<Typography sx={ { flex: 1, fontSize: 13, fontWeight: 650 } }>
									{ sprintf( _n( '%d delivery did not get through after every retry', '%d deliveries did not get through after every retry', cfg.failed.length ), cfg.failed.length ) }
								</Typography>
								<Button size="small" variant="contained" disabled={ busy } onClick={ () => run( api.resendWebhooks(), __( 'Sent again. See the latest deliveries above.' ) ) } data-dk="webhook-resend-all">
									{ __( 'Send all again' ) }
								</Button>
							</Stack>
							{ cfg.failed.slice( 0, 10 ).map( ( f ) => (
								<Stack key={ f.payment } direction="row" spacing={ 1 } alignItems="center" sx={ { fontSize: 12.5, py: 0.25 } }>
									<Box sx={ { minWidth: 140 } }>{ fmtTime( f.at ) }</Box>
									<Box sx={ { flex: 1 } }>{ f.event } #{ f.ref || f.payment }{ f.order ? ' · ' + sprintf( __( 'order #%d' ), f.order ) : '' }</Box>
									<Button size="small" disabled={ busy } onClick={ () => run( api.resendWebhooks( f.payment ), __( 'Sent again. See the latest deliveries above.' ) ) } data-dk="webhook-resend-one">
										{ __( 'Send again' ) }
									</Button>
								</Stack>
							) ) }
						</Box>
					) }
				</Box>
			) }
		</Card>
	);
}

function SmsCard() {
	const [ cfg, setCfg ] = useState( null );
	const [ token, setToken ] = useState( '' ); // never echoed back; typed fresh
	const [ testTo, setTestTo ] = useState( '' );
	const [ msg, setMsg ] = useState( null ); // { ok, text }
	const [ busy, setBusy ] = useState( false );
	const [ openTpl, setOpenTpl ] = useState( null ); // which message editor is expanded
	const [ showGuide, setShowGuide ] = useState( false ); // reopen the setup guide after setup

	useEffect( () => {
		api.getSms().then( setCfg ).catch( () => setCfg( null ) );
	}, [] );
	if ( ! cfg ) {
		return null;
	}

	const save = async ( patch = {} ) => {
		setBusy( true );
		try {
			const body = { ...patch };
			if ( token.trim() ) {
				body.token = token.trim();
			}
			const next = await api.saveSms( body );
			setCfg( next );
			if ( body.token ) {
				setToken( '' );
			}
			setMsg( { ok: true, text: __( 'SMS settings saved.' ) } );
		} catch ( e ) {
			setMsg( { ok: false, text: e.message || __( 'Could not save.' ) } );
		} finally {
			setBusy( false );
		}
	};
	const sendTest = async () => {
		setBusy( true );
		setMsg( null );
		try {
			await save( {} ); // persist any pending edits first
			await api.testSms( testTo );
			setMsg( { ok: true, text: sprintf( __( 'Test text sent to %s — check the phone. 🎉' ), testTo ) } );
			api.getSms().then( setCfg ).catch( () => {} );
		} catch ( e ) {
			setMsg( { ok: false, text: e.message || __( 'Twilio refused the message.' ) } );
		} finally {
			setBusy( false );
		}
	};
	const toggle = ( label, key, hint ) => (
		<Stack direction="row" alignItems="center" spacing={ 1 } sx={ { py: 0.25 } }>
			<Switch checked={ !! cfg[ key ] } onChange={ ( e ) => { const v = e.target.checked; setCfg( { ...cfg, [ key ]: v } ); save( { [ key ]: v } ); } } />
			<Box>
				<Typography sx={ { fontSize: 13.5, fontWeight: 600, color: tokens.ink } }>{ label }</Typography>
				{ hint && <Typography sx={ { fontSize: 12, color: tokens.muted } }>{ hint }</Typography> }
			</Box>
		</Stack>
	);

	// Expandable per-trigger message editor: exactly what the guest receives,
	// with {placeholders} in restaurant terms and a live preview.
	const SAMPLE = { '{venue}': cfg.venue || __( 'Your Restaurant' ), '{name}': 'Alex', '{party}': '4', '{date}': __( 'Fri 8 Aug' ), '{time}': '19:00', '{order}': '42' }; // wording-ignore
	const tplEditor = ( tplKey, placeholders ) => {
		const isOpen = openTpl === tplKey;
		const custom = ( cfg[ tplKey ] || '' ).trim();
		const effective = custom || ( cfg.tplDefaults ? cfg.tplDefaults[ tplKey ] : '' );
		const preview = placeholders.reduce( ( t, p ) => t.split( p ).join( SAMPLE[ p ] || p ), effective );
		const segments = preview.length <= 160 ? 1 : Math.ceil( preview.length / 153 );
		return (
			<Box sx={ { ml: 6, mb: 0.75 } }>
				<Button size="small" onClick={ () => setOpenTpl( isOpen ? null : tplKey ) } sx={ { color: tokens.muted, minWidth: 0, p: 0, fontSize: 12 } }>
					{ isOpen ? '▾' : '▸' } { __( 'Customise message' ) }{ custom && ! isOpen ? ' · ' + __( 'edited' ) : '' }
				</Button>
				{ isOpen && (
					<Box sx={ { mt: 0.75, p: 1.5, borderRadius: '10px', bgcolor: tokens.soft, border: `1px solid ${ tokens.border }`, maxWidth: 560 } }>
						<TextField
							size="small" multiline minRows={ 2 } fullWidth
							value={ cfg[ tplKey ] || '' }
							placeholder={ cfg.tplDefaults ? cfg.tplDefaults[ tplKey ] : '' }
							onChange={ ( e ) => setCfg( { ...cfg, [ tplKey ]: e.target.value } ) }
							onBlur={ () => save( { [ tplKey ]: cfg[ tplKey ] || '' } ) }
						/>
						<Stack direction="row" spacing={ 0.5 } flexWrap="wrap" useFlexGap alignItems="center" sx={ { mt: 0.75 } }>
							<Typography sx={ { fontSize: 11.5, color: tokens.muted2, mr: 0.25 } }>{ __( 'Insert:' ) }</Typography>
							{ placeholders.map( ( p ) => (
								<Chip key={ p } label={ p } size="small" onClick={ () => setCfg( { ...cfg, [ tplKey ]: ( cfg[ tplKey ] || effective ) + ' ' + p } ) }
									sx={ { bgcolor: tokens.surface, border: `1px solid ${ tokens.border }`, fontFamily: 'monospace', fontSize: 11, cursor: 'pointer' } } />
							) ) }
							{ custom && (
								<Button size="small" onClick={ () => { setCfg( { ...cfg, [ tplKey ]: '' } ); save( { [ tplKey ]: '' } ); } } sx={ { color: tokens.muted, fontSize: 11.5, ml: 'auto' } }>
									{ __( 'Reset to standard' ) }
								</Button>
							) }
						</Stack>
						<Typography sx={ { fontSize: 12, color: tokens.ink2, mt: 1, p: 1, bgcolor: tokens.surface, borderRadius: '8px', border: `1px dashed ${ tokens.border2 }` } }>
							📱 { preview }
						</Typography>
						<Typography sx={ { fontSize: 11, color: tokens.muted2, mt: 0.5 } }>
							≈ { sprintf(
								_n(
									'%d text per guest at Twilio’s rate. Keep it under 160 characters to stay at one.',
									'%d texts per guest at Twilio’s rate. Keep it under 160 characters to stay at one.',
									segments
								),
								segments
							) }
						</Typography>
					</Box>
				) }
			</Box>
		);
	};

	return (
		<Card sx={ { p: 2.5, mt: 2 } }>
			<Stack direction="row" alignItems="center" spacing={ 1.25 } sx={ { mb: 0.5 } }>
				<Typography sx={ { fontWeight: 700, fontSize: 16 } }>{ __( 'Text messages (SMS)' ) }</Typography>
				<Chip label={ __( 'Beta' ) } size="small" sx={ { bgcolor: tokens.violetSoft, color: tokens.violet, fontWeight: 700 } } />
				{ cfg.enabled && cfg.sid && cfg.tokenSet && cfg.from ? (
					<Chip icon={ <CheckCircleIcon sx={ { fontSize: 15 } } /> } label={ __( 'Connected' ) } size="small" sx={ { bgcolor: tokens.greenSoft, color: tokens.green, fontWeight: 700 } } />
				) : (
					<Chip label={ __( 'Not set up' ) } size="small" sx={ { bgcolor: tokens.soft, color: tokens.muted, fontWeight: 600 } } />
				) }
				{ cfg.sentMonth > 0 && (
					<Chip label={ sprintf( __( '%d sent this month' ), cfg.sentMonth ) } size="small" sx={ { bgcolor: tokens.accentSoft, color: tokens.accentDark, fontWeight: 600 } } />
				) }
			</Stack>
			<Typography sx={ { fontSize: 13, color: tokens.muted, mb: 2 } }>
				{ tx(
					__( 'Booking confirmations, reminders, “your table is ready” and “order ready for collection” — sent through %s, so you pay Twilio’s raw price (fractions of a penny per text) and DineKit never sees your messages.' ),
					<strong>{ __( 'your own Twilio account' ) }</strong>
				) }
				{ ' ' }<strong>{ __( 'Beta:' ) }</strong>{ ' ' }
				{ __( 'new in this release and still being field-tested — everything is off until you switch it on, and the test button below tells you straight away whether your setup works.' ) }
			</Typography>

			{ /* Walk the owner to the exact spots in the Twilio console — "get
			     your keys" is not enough for someone who has never seen it.
			     Auto-shown until connected, reopenable afterwards. */ }
			{ cfg.sid && cfg.tokenSet && cfg.from && (
				<Button size="small" onClick={ () => setShowGuide( ! showGuide ) } sx={ { color: tokens.muted, mb: 1, p: 0, fontSize: 12 } }>
					{ showGuide ? '▾' : '▸' } { __( 'Twilio setup guide' ) }
				</Button>
			) }
			{ ( showGuide || ! ( cfg.sid && cfg.tokenSet && cfg.from ) ) && (
				<Box sx={ { mb: 2, px: 1.75, py: 1.5, borderRadius: '10px', bgcolor: tokens.accentSoft, border: `1px solid ${ tokens.border }` } }>
					<Typography sx={ { fontSize: 12.5, fontWeight: 700, color: tokens.accentDark, mb: 0.75 } }>{ __( 'Where to find these (5 minutes, free):' ) }</Typography>
					<Box component="ol" sx={ { m: 0, pl: 2.5, fontSize: 12.5, color: tokens.ink2, '& li': { mb: 0.5, lineHeight: 1.5 } } }>
						<li>
							{ tx(
								__( 'Create a free account at %s (no card needed for the trial).' ),
								// wording-ignore-next-line
								<Link href="https://console.twilio.com" target="_blank" rel="noreferrer">console.twilio.com <OpenInNewIcon sx={ { fontSize: 12 } } /></Link>
							) }
						</li>
						<li>
							{ tx(
								__( 'Your %1$s (starts with “AC”) sits right on the console home page, next to an %2$s link — copy the SID here, then open that link.' ),
								<strong>{ __( 'Account SID' ) }</strong>,
								<strong>{ __( '“API keys and Auth tokens”' ) }</strong>
							) }
						</li>
						<li>
							{ tx(
								__( 'On that page open the %1$s tab and copy the %2$s (press Show — nothing to create). That’s it: Account SID + Auth Token, both from the same page.' ),
								<strong>{ __( 'Auth Tokens' ) }</strong>,
								<strong>{ __( 'Primary auth token' ) }</strong>
							) }
							<br />
							<em>{ __( 'Careful:' ) }</em>{ ' ' }
							{ tx(
								__( 'Twilio has %1$s and they can’t be mixed — an %2$s only works with the %3$s, and an %4$s only works with its own %5$s. DineKit accepts either pair; mixing them is the #1 cause of a red “Authenticate” error. If Twilio asks for a %6$s anywhere, keep %7$s — it’s where Twilio processes requests, not where your texts can go.' ),
								<strong>{ __( 'two separate credential pairs' ) }</strong>,
								<strong>{ __( 'Account SID (AC…)' ) }</strong>,
								<strong>{ __( 'Auth Token' ) }</strong>,
								<strong>{ __( 'API key (SK…)' ) }</strong>,
								<strong>{ __( 'Client Secret' ) }</strong>,
								<strong>{ __( 'region' ) }</strong>,
								<strong>{ __( 'United States (US1)' ) }</strong>
							) }
						</li>
						<li>
							{ tx(
								__( 'Before Twilio hands out %1$s number — even the free trial one — it makes you complete a one-time %2$s (~5 minutes: pick %3$s, name, address, sometimes photo ID). Regulators require this of every SMS provider, so there’s no way around it. Twilio then reviews it (up to 2–3 days) and emails you %4$s — nothing number-related works until that email arrives.' ),
								<em>{ __( 'any' ) }</em>,
								<strong>{ __( 'compliance profile' ) }</strong>,
								<strong>{ __( '“Individual”' ) }</strong>,
								<em>{ __( '“Business Profile Approved”' ) }</em>
							) }
						</li>
						<li>
							{ tx(
								__( 'Once approved, claim your %1$s: on the console home press %2$s, or go to %3$s (Twilio shows different doors to the same room, and trial accounts get exactly one number). If every path still demands an upgrade, that’s Twilio’s trial policy for your country — the ~£20/$20 top-up isn’t a fee, it becomes SMS credit (a number is ~£1–2/month and texts are fractions of a penny). Numbers you own are listed under %4$s — paste yours here with the country code. (Numbers shown in Twilio’s demo pages are %5$s yours — only Active numbers count.)' ),
								<strong>{ __( 'one free trial number' ) }</strong>,
								<strong>{ __( '“Start SMS trial” / “Try out SMS”' ) }</strong>,
								<Link href="https://console.twilio.com/us1/develop/phone-numbers/manage/search" target="_blank" rel="noreferrer">{ __( 'get a number' ) } <OpenInNewIcon sx={ { fontSize: 12 } } /></Link>,
								<Link href="https://console.twilio.com/us1/develop/phone-numbers/manage/incoming" target="_blank" rel="noreferrer">{ __( 'active numbers' ) } <OpenInNewIcon sx={ { fontSize: 12 } } /></Link>,
								<em>{ __( 'not' ) }</em>
							) }
							<br />
							<em>{ __( 'Skip the number entirely:' ) }</em>{ ' ' }
							{ tx(
								__( 'on a %1$s account, venues in the UK (and most countries outside North America) can put their %2$s in the sender field instead — texts arrive “from CopperOak”, no number, no number paperwork. Guests can’t reply to a name, which is fine for DineKit’s one-way notifications.' ),
								<strong>{ __( 'paid' ) }</strong>,
								<strong>{ __( 'restaurant name' ) }</strong>
							) }
						</li>
						<li>
							{ tx(
								__( '%1$s can only text numbers you’ve verified — the mobile you signed up with already is; add others under %2$s. Twilio also prefixes each trial text with “Sent from your Twilio trial account”. Upgrading removes both limits.' ),
								<strong>{ __( 'Trial accounts' ) }</strong>,
								<Link href="https://console.twilio.com/us1/develop/phone-numbers/manage/verified" target="_blank" rel="noreferrer">{ __( 'Verified Caller IDs' ) } <OpenInNewIcon sx={ { fontSize: 12 } } /></Link>
							) }
						</li>
						<li>
							{ tx(
								__( 'Flip %1$s on and use %2$s below — to your verified mobile.' ),
								<strong>{ __( 'Enable SMS' ) }</strong>,
								<strong>{ __( 'Send a test text' ) }</strong>
							) }
						</li>
					</Box>
				</Box>
			) }

			{ /* One credential per row, each saying what it is and where it lives —
			     same self-explaining pattern as the toggles below. */ }
			<Stack spacing={ 1.5 } sx={ { mb: 2 } }>
				<Box>
					<Typography sx={ { fontSize: 13.5, fontWeight: 600, color: tokens.ink } }>{ __( 'Account SID' ) }</Typography>
					<Typography sx={ { fontSize: 12, color: tokens.muted, mb: 0.5 } }>
						{ __( 'Your Twilio account’s ID — starts “AC” (or “SK” if you made an API key). It sits on the Twilio console home page, next to the “API keys and Auth tokens” link.' ) }
					</Typography>
					<TextField size="small" value={ cfg.sid || '' } placeholder={ __( 'ACxxxxxxxx… or SKxxxxxxxx…' ) } sx={ { width: { xs: '100%', sm: 360 } } }
						onChange={ ( e ) => setCfg( { ...cfg, sid: e.target.value } ) } onBlur={ () => save( { sid: cfg.sid } ) } />
				</Box>
				<Box>
					<Typography sx={ { fontSize: 13.5, fontWeight: 600, color: tokens.ink } }>
						{ __( 'Auth Token' ) } { cfg.tokenSet && <Box component="span" sx={ { color: tokens.green, fontWeight: 700, fontSize: 12.5 } }>· { __( 'saved' ) } ✓</Box> }
					</Typography>
					<Typography sx={ { fontSize: 12, color: tokens.muted, mb: 0.5 } }>
						{ tx(
							__( 'The password that pairs with the ID above: an AC… SID takes the %1$s (Auth Tokens tab, press Show), an SK… key takes its %2$s. The pairs can’t be mixed.' ),
							<strong>{ __( 'Auth Token' ) }</strong>,
							<strong>{ __( 'Client Secret' ) }</strong>
						) }
					</Typography>
					<TextField size="small" type="password" value={ token } placeholder={ cfg.tokenSet ? __( '•••••••• (leave blank to keep)' ) : __( 'Paste the Auth Token or Client Secret' ) }
						onChange={ ( e ) => setToken( e.target.value ) } onBlur={ () => token.trim() && save( {} ) } sx={ { width: { xs: '100%', sm: 360 } } } />
				</Box>
				<Box>
					<Typography sx={ { fontSize: 13.5, fontWeight: 600, color: tokens.ink } }>{ __( 'Send from' ) }</Typography>
					<Typography sx={ { fontSize: 12, color: tokens.muted, mb: 0.5 } }>
						{ tx(
							__( 'The Twilio number texts come from — copy it exactly from Phone Numbers → Active numbers, with country code (+44…). On a %s account in the UK & most countries you can use your restaurant’s name instead (max 11 letters, guests can’t reply — not US/Canada).' ),
							<strong>{ __( 'paid' ) }</strong>
						) }
					</Typography>
					<TextField size="small" value={ cfg.from || '' } placeholder={ __( '+44 7911 123456 or CopperOak' ) } sx={ { width: { xs: '100%', sm: 280 } } }
						onChange={ ( e ) => setCfg( { ...cfg, from: e.target.value } ) } onBlur={ () => save( { from: cfg.from } ) } />
				</Box>
				<Box>
					<Typography sx={ { fontSize: 13.5, fontWeight: 600, color: tokens.ink } }>{ __( 'Country dial code' ) }</Typography>
					<Typography sx={ { fontSize: 12, color: tokens.muted, mb: 0.5 } }>
						{ __( 'Turns guests’ local numbers into international ones before sending (07700 900123 → +447700900123). Set once — “44” for the UK.' ) }
					</Typography>
					<TextField size="small" value={ cfg.cc || '' } placeholder="44" sx={ { width: 100 } }
						onChange={ ( e ) => setCfg( { ...cfg, cc: e.target.value } ) } onBlur={ () => save( { cc: cfg.cc } ) } />
				</Box>
			</Stack>

			{ toggle( __( 'Enable SMS' ), 'enabled', __( 'Master switch — nothing sends while this is off.' ) ) }
			{ toggle( __( 'Booking confirmation text' ), 'confirm', __( 'When a booking is confirmed (once per booking).' ) ) }
			{ tplEditor( 'tpl_confirm', [ '{venue}', '{name}', '{party}', '{date}', '{time}' ] ) }
			<Stack direction="row" alignItems="center" spacing={ 1 }>
				{ toggle( __( 'Booking reminder text' ), 'remind', __( 'Sent automatically before the booking.' ) ) }
				<TextField size="small" type="number" value={ cfg.remind_hours } sx={ { width: 84 } }
					onChange={ ( e ) => setCfg( { ...cfg, remind_hours: Math.max( 1, Math.min( 48, parseInt( e.target.value, 10 ) || 1 ) ) } ) }
					onBlur={ () => save( { remind_hours: cfg.remind_hours } ) } />
				<Typography sx={ { fontSize: 12.5, color: tokens.muted } }>{ __( 'hours before' ) }</Typography>
			</Stack>
			{ tplEditor( 'tpl_remind', [ '{venue}', '{name}', '{party}', '{date}', '{time}' ] ) }
			{ toggle( __( '“Your table is ready” button' ), 'waitlist', __( 'Shows on waitlisted/pending bookings with a phone number.' ) ) }
			{ tplEditor( 'tpl_ready', [ '{venue}', '{name}' ] ) }
			{ toggle( __( '“Order ready for collection” text' ), 'order_ready', __( 'When the kitchen marks a collection order ready.' ) ) }
			{ tplEditor( 'tpl_order', [ '{venue}', '{name}', '{order}' ] ) }

			<Divider sx={ { my: 1.5 } } />
			<Stack direction="row" spacing={ 1 } alignItems="center" flexWrap="wrap" useFlexGap>
				<TextField size="small" placeholder={ __( 'Your mobile, e.g. 07700 900123' ) } value={ testTo } onChange={ ( e ) => setTestTo( e.target.value ) } sx={ { width: 240 } } />
				<Button variant="outlined" disabled={ busy || ! testTo.trim() } onClick={ sendTest }>{ __( 'Send a test text' ) }</Button>
				{ busy && <CircularProgress size={ 16 } /> }
			</Stack>
			{ msg && (
				<Typography sx={ { fontSize: 13, fontWeight: 600, mt: 1, color: msg.ok ? tokens.green : tokens.red } }>
					{ msg.ok ? '✓ ' : '✗ ' }{ msg.text }
				</Typography>
			) }
			<Typography sx={ { fontSize: 12, color: tokens.muted2, mt: 1.5 } }>
				{ tx(
					__( 'On a Twilio %s: texts only reach numbers you’ve verified in the Twilio console (up to 5), every message is prefixed “Sent from your Twilio trial account”, and you have a small free credit. Upgrading removes all three limits. Messages are sent to Twilio only when a trigger fires — disclosed under “External services” in the readme.' ),
					<strong>{ __( 'trial' ) }</strong>
				) }
			</Typography>
		</Card>
	);
}
