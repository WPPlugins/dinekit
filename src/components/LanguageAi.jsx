import React, { useRef, useState } from 'react';
import { Box, Stack, Typography, Button, LinearProgress, Alert, Link } from '../ui';
import { tokens } from '../theme';
import { api } from '../api/client';
import { __, sprintf, tx } from '../lib/i18n';

const BATCH = 60;

// Optional: fill in one language with Claude, using the restaurant's own
// Anthropic API key (saved on the Wording screen). `missing` and `redo` are the
// items a run would send: row ids for the menu, English phrases for DineKit's
// own text. Text typed by hand is never sent or overwritten (the server checks
// too, see includes/languages.php).
export default function LanguageAi( { lang, what, hasKey, missing, redo, onResult, navigate } ) {
	const [ busy, setBusy ] = useState( false );
	const [ progress, setProgress ] = useState( null );
	const [ note, setNote ] = useState( null );
	const stopRef = useRef( false );

	const run = async ( mode ) => {
		const todo = 'all' === mode ? redo : missing;
		if ( ! todo.length ) {
			return;
		}
		stopRef.current = false;
		setBusy( true );
		setNote( null );
		setProgress( { done: 0, total: todo.length } );
		let translated = 0;
		let rejected = 0;
		let size = BATCH;
		let i = 0;
		let failure = '';
		while ( i < todo.length && ! stopRef.current ) {
			const batch = todo.slice( i, i + size );
			try {
				const d = await api.translateLanguage( lang.code, what, batch, mode );
				translated += d.translated || 0;
				rejected += ( d.rejected || [] ).length;
				onResult( d );
				i += batch.length;
				setProgress( { done: i, total: todo.length } );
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
					? sprintf( __( 'Done: %1$d phrases translated. %2$d could not be used and were skipped — you can translate those by hand.' ), translated, rejected )
					: sprintf( __( 'Done: %d phrases translated. Please read through them, the allergen and dietary ones first.' ), translated ),
			} );
		}
	};

	return (
		<Box data-dk="lang-ai" sx={ { mt: 2, pt: 2, borderTop: `1px solid ${ tokens.border }` } }>
			<Typography sx={ { fontWeight: 650, fontSize: 14 } }>{ __( 'Translate with AI (optional)' ) }</Typography>
			<Typography sx={ { color: tokens.muted, fontSize: 13, mt: 0.5 } }>
				{ 'menu' === what
					? sprintf( __( 'Claude translates your dish names, descriptions, sizes and options into %s, using your own Claude API key. Only the menu text in this list is sent to Anthropic: never prices, guests or orders. Anything typed by hand is never changed, and you can correct every result.' ), lang.name )
					: sprintf( __( 'Claude translates DineKit’s own text into %s, using your own Claude API key. Only DineKit’s text is sent. Anything typed by hand is never changed, and you can correct every result.' ), lang.name ) }
			</Typography>
			{ ! hasKey ? (
				<Typography sx={ { fontSize: 13, mt: 1 } }>
					{ tx( __( 'No key saved yet. %s, then come back here.' ), <Link key="k" href="#/wording" onClick={ ( e ) => { if ( navigate ) { e.preventDefault(); navigate( 'wording' ); } } }>{ __( 'Add your Claude API key on the Wording screen' ) }</Link> ) }
				</Typography>
			) : (
				<Stack direction="row" spacing={ 1.5 } alignItems="center" flexWrap="wrap" useFlexGap sx={ { mt: 1.5 } }>
					<Button variant="contained" data-dk="lang-ai-run" onClick={ () => run( 'missing' ) } disabled={ busy || ! missing.length }>
						{ sprintf( __( 'Translate what is missing (%d)' ), missing.length ) }
					</Button>
					<Button variant="outlined" onClick={ () => run( 'all' ) } disabled={ busy || ! redo.length }>{ __( 'Redo all AI translations' ) }</Button>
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
		</Box>
	);
}
