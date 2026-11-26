import React, { useRef, useState } from 'react';
import { Box, Stack, Typography, TextField, Button, LinearProgress, Alert, Link } from '../ui';
import { tokens } from '../theme';
import { api } from '../api/client';
import { __, sprintf, tx } from '../lib/i18n';
import Card from './ui/Card';

const BATCH = 60;

// Optional: translate every phrase with Claude, using the restaurant's own
// Anthropic API key. The server sends only DineKit's interface text and never
// overwrites a phrase someone reworded by hand (includes/wording.php).
export default function WordingAiPanel( { ai, keysUrl, catalog, map, aiMade, onSettings, onResult } ) {
	const [ language, setLanguage ] = useState( ai.language || '' );
	const [ key, setKey ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ progress, setProgress ] = useState( null ); // { done, total }
	const [ note, setNote ] = useState( null ); // { severity, text }
	const stopRef = useRef( false );

	const saveSettings = ( body ) => api.saveWordingAi( body )
		.then( ( d ) => {
			onSettings( d );
			return d;
		} )
		.catch( ( e ) => {
			setNote( { severity: 'error', text: e.message } );
			throw e;
		} );

	const saveKey = () => saveSettings( { key, language } ).then( () => {
		setKey( '' );
		setNote( { severity: 'success', text: __( 'Key saved. It stays on your site and is never shown again.' ) } );
	} ).catch( () => {} );

	// Which phrases a run would send: never hand-edited ones; "missing" also
	// skips phrases the AI already did.
	const pending = ( mode ) => catalog.map( ( r ) => r.text ).filter( ( t ) => {
		const handEdited = map[ t ] && ! aiMade[ t ];
		if ( handEdited ) {
			return false;
		}
		return 'all' === mode || ! map[ t ];
	} );

	const run = async ( mode ) => {
		if ( ! language.trim() ) {
			setNote( { severity: 'error', text: __( 'Type the language to translate into first, for example “German”.' ) } );
			return;
		}
		if ( language !== ai.language ) {
			try {
				await saveSettings( { language } );
			} catch ( e ) {
				return;
			}
		}
		const todo = pending( mode );
		if ( ! todo.length ) {
			setNote( { severity: 'info', text: __( 'Nothing to translate — every phrase already has wording.' ) } );
			return;
		}
		stopRef.current = false;
		setBusy( true );
		setNote( null );
		setProgress( { done: 0, total: todo.length } );
		let done = 0;
		let translated = 0;
		let rejected = 0;
		let size = BATCH;
		let i = 0;
		let failure = '';
		while ( i < todo.length && ! stopRef.current ) {
			const batch = todo.slice( i, i + size );
			try {
				const d = await api.translateWording( batch, mode );
				translated += d.translated || 0;
				rejected += ( d.rejected || [] ).length;
				onResult( d );
				i += batch.length;
				done = i;
				setProgress( { done, total: todo.length } );
				size = BATCH;
			} catch ( e ) {
				// Too long for one answer: try the same phrases in smaller pieces.
				if ( 413 === e.status && size > 5 ) {
					size = Math.max( 5, Math.floor( size / 2 ) );
					continue;
				}
				failure = e.message;
				break;
			}
		}
		setBusy( false );
		setProgress( null );
		if ( failure ) {
			setNote( { severity: 'error', text: sprintf( __( '%1$s (%2$d phrases were translated before this and are kept.)' ), failure, translated ) } );
		} else if ( stopRef.current ) {
			setNote( { severity: 'info', text: sprintf( __( 'Stopped. %d phrases were translated and are kept.' ), translated ) } );
		} else {
			setNote( {
				severity: rejected ? 'warning' : 'success',
				text: rejected
					? sprintf( __( 'Done: %1$d phrases translated. %2$d came back without their placeholders and were skipped — you can word those by hand.' ), translated, rejected )
					: sprintf( __( 'Done: %d phrases translated. Check the allergen and legal ones (filter “Allergens & legal”), then reload to see DineKit in your language.' ), translated ),
			} );
		}
	};

	const missingCount = catalog ? pending( 'missing' ).length : 0;

	return (
		<Card sx={ { mb: 2 } }>
			<Typography sx={ { fontWeight: 650, fontSize: 15 } }>{ __( 'Translate with AI (optional)' ) }</Typography>
			<Typography sx={ { color: tokens.muted, fontSize: 13.5, mt: 0.5, mb: 2 } }>
				{ __( 'Let Claude translate every phrase into your language in one go, using your own Claude API key — you pay Anthropic directly: roughly £1–2 to translate all of DineKit the first time, and pennies for the new text after an update. Only DineKit’s own text is sent: never your menu, guests, orders or any other data. Anything you have reworded by hand is never changed, and you can edit or reset every translation afterwards.' ) }
			</Typography>

			<Stack direction="row" spacing={ 2 } flexWrap="wrap" useFlexGap alignItems="flex-start">
				<TextField
					size="small"
					label={ __( 'Translate into' ) }
					placeholder={ __( 'e.g. German, or German (Austria)' ) }
					value={ language }
					onChange={ ( e ) => setLanguage( e.target.value ) }
					onBlur={ () => language !== ai.language && saveSettings( { language } ).catch( () => {} ) }
					sx={ { flex: '1 1 220px' } }
				/>
				{ ai.hasKey ? (
					<Stack direction="row" spacing={ 1 } alignItems="center" sx={ { flex: '1 1 260px', minHeight: 40 } }>
						<Typography sx={ { fontSize: 13.5, color: tokens.green || tokens.ink } }>{ __( '✓ Claude API key saved' ) }</Typography>
						<Button size="small" onClick={ () => saveSettings( { removeKey: true } ).catch( () => {} ) } disabled={ busy }>{ __( 'Remove key' ) }</Button>
					</Stack>
				) : (
					<Stack direction="row" spacing={ 1 } sx={ { flex: '1 1 320px' } }>
						<TextField
							size="small"
							type="password"
							autoComplete="off"
							label={ __( 'Your Claude API key' ) }
							placeholder="sk-ant-…" // wording-ignore
							value={ key }
							onChange={ ( e ) => setKey( e.target.value ) }
							sx={ { flex: 1 } }
						/>
						<Button variant="outlined" onClick={ saveKey } disabled={ ! key.trim() }>{ __( 'Save key' ) }</Button>
					</Stack>
				) }
			</Stack>
			{ ! ai.hasKey && (
				<Typography sx={ { fontSize: 12.5, color: tokens.muted, mt: 1 } }>
					{ tx( __( 'No key yet? %s — create an account, add a little credit, and create a key.' ), <Link key="k" href={ keysUrl } target="_blank" rel="noopener noreferrer">{ __( 'Get a Claude API key' ) }</Link> ) }
				</Typography>
			) }

			{ ai.hasKey && (
				<Stack direction="row" spacing={ 1.5 } alignItems="center" flexWrap="wrap" useFlexGap sx={ { mt: 2 } }>
					<Button variant="contained" onClick={ () => run( 'missing' ) } disabled={ busy || ! missingCount }>
						{ sprintf( __( 'Translate new text (%d)' ), missingCount ) }
					</Button>
					<Button variant="outlined" onClick={ () => run( 'all' ) } disabled={ busy }>{ __( 'Redo all AI translations' ) }</Button>
					{ busy && <Button color="error" onClick={ () => { stopRef.current = true; } }>{ __( 'Stop' ) }</Button> }
				</Stack>
			) }

			{ progress && (
				<Box sx={ { mt: 2 } }>
					<LinearProgress variant="determinate" value={ progress.total ? ( 100 * progress.done ) / progress.total : 0 } />
					<Typography sx={ { fontSize: 12.5, color: tokens.muted, mt: 0.5 } }>
						{ sprintf( __( 'Translating… %1$d of %2$d phrases' ), progress.done, progress.total ) }
					</Typography>
				</Box>
			) }
			{ note && <Alert severity={ note.severity } sx={ { mt: 2 } }>{ note.text }</Alert> }
		</Card>
	);
}
