import React, { useEffect, useRef, useState } from 'react';
import { Box, Stack, Typography, TextField, MenuItem, Select, Chip, CircularProgress, Divider, Button } from '../ui';
import { tokens } from '../theme';
import { copyToClipboard } from '../lib/copy-text';
import { api } from '../api/client';
import Page from './ui/Page';
import PageHeader from './ui/PageHeader';
import Card from './ui/Card';
import PageTour from './PageTour';
import { __, sprintf } from '../lib/i18n';

const PLACEHOLDERS = [ '{name}', '{number}', '{site}', '{date}', '{time}' ];

export default function EmailsView() {
	const [ cfg, setCfg ] = useState( null );
	const [ sel, setSel ] = useState( '' );
	const [ preview, setPreview ] = useState( null );
	const debounce = useRef( null );
	const [ testTo, setTestTo ] = useState( '' );
	const [ testing, setTesting ] = useState( false );
	const [ testResult, setTestResult ] = useState( null );

	useEffect( () => {
		api.getEmails().then( ( c ) => {
			setCfg( c );
			const first = Object.keys( c.templates )[ 0 ];
			setSel( first );
		} );
	}, [] );

	// Refresh the preview when the selected template changes (after any pending save).
	useEffect( () => {
		if ( sel ) {
			api.previewEmail( sel ).then( setPreview );
		}
	}, [ sel ] );

	// Persist + refresh preview (debounced) on any edit.
	const persist = ( next ) => {
		setCfg( next );
		clearTimeout( debounce.current );
		debounce.current = setTimeout( () => {
			api.saveEmails( next ).then( () => api.previewEmail( sel ).then( setPreview ) );
		}, 500 );
	};

	// Test send: save any pending edit first, so the test uses what is on screen.
	const sendTest = () => {
		setTesting( true );
		setTestResult( null );
		clearTimeout( debounce.current );
		api.saveEmails( cfg )
			.then( () => api.testEmail( testTo.trim(), sel ) )
			.then( setTestResult )
			.catch( ( e ) => setTestResult( { ok: false, error: ( e && e.message ) || '' } ) )
			.finally( () => setTesting( false ) );
	};

	const setBrand = ( patch ) => persist( { ...cfg, ...patch } );
	const setTpl = ( key, patch ) => persist( {
		...cfg,
		templates: { ...cfg.templates, [ key ]: { ...cfg.templates[ key ], ...patch } },
	} );

	if ( ! cfg ) {
		return <Page><Box sx={ { display: 'flex', justifyContent: 'center', mt: 8 } }><CircularProgress /></Box></Page>;
	}

	const tpl = cfg.templates[ sel ] || {};

	return (
		<Page>
			<PageHeader
				title={ __( 'Emails' ) }
				subtitle={ __( 'Brand your guest emails and reword them however you like — the order and booking details are always included automatically.' ) }
			/>
			<PageTour
				id="emails"
				title={ __( 'Branded emails' ) }
				points={ [
					__( 'Set your logo, accent colour, sender name and footer once — every email uses them.' ),
					sprintf( __( 'Reword each email’s subject and intro; use %s placeholders.' ), PLACEHOLDERS.join( ', ' ) ),
					__( 'The live preview on the right shows exactly what guests receive.' ),
				] }
			/>

			<Box sx={ { display: 'grid', gridTemplateColumns: { xs: '1fr', md: '1fr 1fr' }, gap: 2, alignItems: 'start' } }>
				<Stack spacing={ 2 }>
					<Card sx={ { p: 2.5 } }>
						<Typography sx={ { fontWeight: 650, fontSize: 15, mb: 1.5 } }>{ __( 'Branding' ) }</Typography>
						<Stack spacing={ 1.5 }>
							<Stack direction="row" spacing={ 1.5 } alignItems="center">
								<Box>
									<Typography sx={ { fontSize: 12.5, fontWeight: 600, color: tokens.muted, mb: 0.5 } }>{ __( 'Accent' ) }</Typography>
									<Box component="input" type="color" value={ cfg.accent } onChange={ ( e ) => setBrand( { accent: e.target.value } ) } sx={ { width: 46, height: 34, p: 0, border: `1px solid ${ tokens.border2 }`, borderRadius: 1, bgcolor: 'transparent', cursor: 'pointer' } } />
								</Box>
								{ /* wording-ignore-next-line */ }
								<TextField label={ __( 'Logo URL' ) } size="small" value={ cfg.logo } onChange={ ( e ) => setBrand( { logo: e.target.value } ) } placeholder="https://…/logo.png" sx={ { flex: 1 } } helperText={ __( 'Optional — falls back to your site name' ) } />
							</Stack>
							<TextField label={ __( 'Sender name' ) } size="small" value={ cfg.from_name } onChange={ ( e ) => setBrand( { from_name: e.target.value } ) } fullWidth />
							<TextField
								label={ __( 'Sender email address' ) }
								size="small"
								type="email"
								value={ cfg.from_email || '' }
								onChange={ ( e ) => setBrand( { from_email: e.target.value } ) }
								fullWidth
								placeholder={ cfg.site_email || '' }
								data-dk="emails-from-email"
								helperText={ cfg.site_email
									? sprintf( __( 'The address guests see your emails come from. Leave empty to use your website’s own address (%s). Use an address at your own website’s domain, otherwise emails may land in spam.' ), cfg.site_email )
									: __( 'The address guests see your emails come from. Use an address at your own website’s domain, otherwise emails may land in spam.' ) }
							/>
							<TextField label={ __( 'Reply-to email' ) } size="small" type="email" value={ cfg.reply_to } onChange={ ( e ) => setBrand( { reply_to: e.target.value } ) } fullWidth helperText={ __( 'Where a guest’s reply goes when they answer one of your emails.' ) } />
							<TextField label={ __( 'Footer text' ) } size="small" value={ cfg.footer } onChange={ ( e ) => setBrand( { footer: e.target.value } ) } fullWidth placeholder={ __( 'e.g. 12 High St · 01234 567890 · Reply to change your booking' ) } />
						</Stack>
					</Card>

					<Card sx={ { p: 2.5 } }>
						<Stack direction="row" alignItems="center" justifyContent="space-between" sx={ { mb: 1.5 } }>
							<Typography sx={ { fontWeight: 650, fontSize: 15 } }>{ __( 'Template' ) }</Typography>
							<Select size="small" value={ sel } onChange={ ( e ) => setSel( e.target.value ) } sx={ { minWidth: 200 } }>
								{ Object.entries( cfg.templates ).map( ( [ key, t ] ) => (
									<MenuItem key={ key } value={ key }>{ t.label }</MenuItem>
								) ) }
							</Select>
						</Stack>
						<Stack spacing={ 1.5 }>
							<TextField label={ __( 'Subject' ) } size="small" value={ tpl.subject || '' } onChange={ ( e ) => setTpl( sel, { subject: e.target.value } ) } fullWidth />
							<TextField label={ __( 'Intro message' ) } size="small" multiline minRows={ 3 } value={ tpl.intro || '' } onChange={ ( e ) => setTpl( sel, { intro: e.target.value } ) } fullWidth />
							<Box>
								<Typography sx={ { fontSize: 12, color: tokens.muted, mb: 0.5 } }>{ __( 'Placeholders (click to copy):' ) }</Typography>
								<Stack direction="row" spacing={ 0.5 } flexWrap="wrap" useFlexGap>
									{ PLACEHOLDERS.map( ( ph ) => (
										<Chip key={ ph } label={ ph } size="small" onClick={ () => copyToClipboard( ph ) } sx={ { fontFamily: 'monospace', bgcolor: tokens.soft, cursor: 'pointer' } } />
									) ) }
								</Stack>
							</Box>
						</Stack>
					</Card>

					<Card sx={ { p: 2.5 } }>
						<Typography sx={ { fontWeight: 650, fontSize: 15, mb: 0.5 } }>{ __( 'Send a test email' ) }</Typography>
						<Typography sx={ { fontSize: 13, color: tokens.muted, mb: 1.5 } }>
							{ __( 'Sends the email chosen above, with sample details, to any address. Use it to check that your website’s emails arrive and how they look.' ) }
						</Typography>
						<Stack direction="row" spacing={ 1 } alignItems="flex-start">
							<TextField
								label={ __( 'Send it to' ) }
								size="small"
								type="email"
								value={ testTo }
								onChange={ ( e ) => { setTestTo( e.target.value ); setTestResult( null ); } }
								sx={ { flex: 1 } }
								data-dk="emails-test-to"
							/>
							<Button variant="contained" onClick={ sendTest } disabled={ testing || ! testTo.trim() } data-dk="emails-test-send">
								{ testing ? __( 'Sending…' ) : __( 'Send test' ) }
							</Button>
						</Stack>
						{ testResult && testResult.ok && (
							<Typography data-dk="emails-test-ok" sx={ { fontSize: 13, color: tokens.green, mt: 1.25 } }>
								{ sprintf( __( 'Sent to %1$s from %2$s. If it has not arrived in a few minutes, check the spam folder. If it is not there either, your website’s email service is not delivering, and whoever looks after your website or hosting can fix that.' ), testResult.to, testResult.from ) }
							</Typography>
						) }
						{ testResult && ! testResult.ok && (
							<Typography data-dk="emails-test-fail" sx={ { fontSize: 13, color: tokens.red, mt: 1.25 } }>
								{ testResult.error
									? sprintf( __( 'Your website could not send the email. It said: %s' ), testResult.error )
									: __( 'Your website could not send the email. Whoever looks after your website or hosting can check its email setup.' ) }
							</Typography>
						) }
					</Card>
				</Stack>

				<Card sx={ { p: 0, overflow: 'hidden', position: { md: 'sticky' }, top: { md: 16 } } }>
					<Box sx={ { px: 2, py: 1.25, borderBottom: `1px solid ${ tokens.border }`, bgcolor: tokens.soft } }>
						<Typography sx={ { fontSize: 12, fontWeight: 700, color: tokens.muted } }>{ __( 'Live preview' ) }</Typography>
						{ preview && <Typography sx={ { fontSize: 13, color: tokens.ink, mt: 0.25 } } noWrap>{ sprintf( __( 'Subject: %s' ), preview.subject ) }</Typography> }
					</Box>
					{ preview ? (
						<Box component="iframe" title={ __( 'Email preview' ) } srcDoc={ preview.html } sx={ { width: '100%', height: 460, border: 0, display: 'block', bgcolor: '#f1f5f9' } } />
					) : (
						<Box sx={ { display: 'flex', justifyContent: 'center', py: 6 } }><CircularProgress size={ 22 } /></Box>
					) }
				</Card>
			</Box>
		</Page>
	);
}
