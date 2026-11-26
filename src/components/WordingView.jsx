import React, { useEffect, useMemo, useRef, useState } from 'react';
import { Box, Stack, Typography, TextField, Button, Chip, CircularProgress, Alert, IconButton, Tooltip, ToggleButton, ToggleButtonGroup } from '../ui';
import UndoIcon from '@mui/icons-material/Undo';
import { tokens } from '../theme';
import { api } from '../api/client';
import { __, sprintf } from '../lib/i18n';
import Page from './ui/Page';
import PageHeader from './ui/PageHeader';
import Card from './ui/Card';
import { useToast } from './Toast';
import WordingAiPanel from './WordingAiPanel';

const PAGE = 60;

// Same rule as the server (includes/wording.php placeholders()): a reworded
// phrase must keep every placeholder, or it would print the wrong values.
const placeholders = ( t ) => ( String( t ).match( /%(?:\d+\$)?[sdfu]|\{[a-z_]+\}/g ) || [] ).sort().join( ' ' );

export default function WordingView() {
	const toast = useToast();
	const [ catalog, setCatalog ] = useState( null );
	const [ map, setMap ] = useState( {} );
	const [ error, setError ] = useState( '' );
	const [ q, setQ ] = useState( '' );
	const [ show, setShow ] = useState( 'all' ); // all | changed | ai | admin | site | sensitive
	const [ limit, setLimit ] = useState( PAGE );
	const [ saving, setSaving ] = useState( false );
	const [ dirtyAdmin, setDirtyAdmin ] = useState( false );
	const [ ai, setAi ] = useState( { hasKey: false, language: '' } );
	const [ aiMade, setAiMade ] = useState( {} );
	const [ keysUrl, setKeysUrl ] = useState( '' );
	const timer = useRef( null );
	const fileRef = useRef( null );

	useEffect( () => {
		api.getWording()
			.then( ( d ) => {
				// Sort by the words, not by leading symbols (" · ", "%s", "✓").
				const key = ( t ) => {
					let k = String( t );
					for ( let i = 0; i < 4; i++ ) {
						k = k.replace( /^[^\p{L}\p{N}%]+/u, '' ).replace( /^%(?:\d+\$)?[sd]/, '' );
					}
					return k.toLowerCase();
				};
				setCatalog( ( d.catalog || [] ).slice().sort( ( a, b ) => key( a.text ).localeCompare( key( b.text ) ) ) );
				setMap( { ...( d.overrides || {} ) } );
				setAi( d.ai || { hasKey: false, language: '' } );
				setAiMade( { ...( d.aiMade || {} ) } );
				setKeysUrl( d.aiKeysUrl || '' );
			} )
			.catch( ( e ) => setError( e.message ) );
	}, [] );

	const save = ( next ) => {
		setSaving( true );
		return api.saveWording( next )
			.then( ( d ) => {
				setMap( { ...( d.overrides || {} ) } );
				setAiMade( { ...( d.aiMade || {} ) } );
				if ( d.rejected && d.rejected.length ) {
					toast.error(
						__( 'Some changes were not saved' ),
						sprintf( __( '%d phrase(s) lost a placeholder such as %%s or {name}. Keep those exactly as they are.' ), d.rejected.length )
					);
				}
			} )
			.catch( ( e ) => toast.error( __( 'Couldn’t save your wording' ), e.message ) )
			.finally( () => setSaving( false ) );
	};

	const setOne = ( row, value ) => {
		const next = { ...map };
		if ( '' === value.trim() || value === row.text ) {
			delete next[ row.text ];
		} else {
			next[ row.text ] = value;
		}
		setMap( next );
		if ( 'admin' === row.where ) {
			setDirtyAdmin( true );
		}
		clearTimeout( timer.current );
		// Don't save a half-typed placeholder — wait until it matches again.
		if ( value.trim() && placeholders( value ) !== placeholders( row.text ) ) {
			return;
		}
		timer.current = setTimeout( () => save( next ), 700 );
	};

	const rows = useMemo( () => {
		if ( ! catalog ) {
			return [];
		}
		const needle = q.trim().toLowerCase();
		return catalog.filter( ( r ) => {
			if ( 'changed' === show && ! map[ r.text ] ) {
				return false;
			}
			if ( 'ai' === show && ! aiMade[ r.text ] ) {
				return false;
			}
			if ( ( 'admin' === show || 'site' === show ) && r.where !== show ) {
				return false;
			}
			if ( 'sensitive' === show && ! r.sensitive ) {
				return false;
			}
			if ( ! needle ) {
				return true;
			}
			return r.text.toLowerCase().includes( needle ) || String( map[ r.text ] || '' ).toLowerCase().includes( needle );
		} );
	}, [ catalog, map, aiMade, q, show ] );

	const changed = Object.keys( map ).length;

	const exportFile = () => {
		const blob = new Blob( [ JSON.stringify( { dinekitWording: 1, overrides: map }, null, 2 ) ], { type: 'application/json' } );
		const a = document.createElement( 'a' );
		a.href = URL.createObjectURL( blob );
		a.download = 'dinekit-wording.json'; // wording-ignore
		a.click();
		URL.revokeObjectURL( a.href );
	};

	const importFile = ( file ) => {
		if ( ! file ) {
			return;
		}
		file.text().then( ( txt ) => {
			let data;
			try {
				data = JSON.parse( txt );
			} catch ( e ) {
				toast.error( __( 'That file couldn’t be read' ), __( 'Choose a wording file exported from DineKit.' ) );
				return;
			}
			const incoming = data && data.overrides && 'object' === typeof data.overrides ? data.overrides : null;
			if ( ! incoming ) {
				toast.error( __( 'That file couldn’t be read' ), __( 'Choose a wording file exported from DineKit.' ) );
				return;
			}
			setDirtyAdmin( true );
			save( { ...map, ...incoming } ).then( () => toast.success( __( 'Wording imported' ) ) );
		} );
	};

	const resetAll = () => {
		// eslint-disable-next-line no-alert
		if ( window.confirm( __( 'Put every phrase back to the original English?' ) ) ) {
			setDirtyAdmin( true );
			save( {} );
		}
	};

	if ( error ) {
		return <Page><Alert severity="error">{ error }</Alert></Page>;
	}
	if ( ! catalog ) {
		return <Page><Box sx={ { display: 'flex', justifyContent: 'center', mt: 8 } }><CircularProgress /></Box></Page>;
	}

	return (
		<Page>
			<PageHeader
				title={ __( 'Wording' ) }
				subtitle={ __( 'DineKit is written in English. Change any word or sentence to your own — or into your own language. Your changes are kept when DineKit updates.' ) }
				actions={ (
					<>
						<Button variant="outlined" onClick={ exportFile } disabled={ ! changed }>{ __( 'Export' ) }</Button>
						<Button variant="outlined" onClick={ () => fileRef.current && fileRef.current.click() }>{ __( 'Import' ) }</Button>
						<input ref={ fileRef } type="file" accept=".json,application/json" hidden onChange={ ( e ) => { importFile( e.target.files[ 0 ] ); e.target.value = ''; } } />
					</>
				) }
			/>

			<Alert severity="info" sx={ { mb: 2 } }>
				{ __( 'This is your main wording: what everyone sees unless they choose another language. To offer guests a second language, or to translate your menu itself, use Setup → Languages.' ) }
			</Alert>

			{ dirtyAdmin && (
				<Alert severity="info" sx={ { mb: 2 } } action={ <Button size="small" onClick={ () => window.location.reload() }>{ __( 'Reload now' ) }</Button> }>
					{ __( 'Saved. Reload the page to see your new wording across the DineKit screens. Your website and emails use it straight away.' ) }
				</Alert>
			) }

			<WordingAiPanel
				ai={ ai }
				keysUrl={ keysUrl }
				catalog={ catalog }
				map={ map }
				aiMade={ aiMade }
				onSettings={ setAi }
				onResult={ ( d ) => {
					setMap( { ...( d.overrides || {} ) } );
					setAiMade( { ...( d.aiMade || {} ) } );
					setDirtyAdmin( true );
				} }
			/>

			<Card sx={ { mb: 2 } }>
				<Stack direction="row" spacing={ 2 } alignItems="center" flexWrap="wrap" useFlexGap>
					<TextField
						size="small"
						value={ q }
						onChange={ ( e ) => { setQ( e.target.value ); setLimit( PAGE ); } }
						placeholder={ __( 'Search for a word or phrase…' ) }
						sx={ { flex: '1 1 260px' } }
					/>
					<ToggleButtonGroup size="small" exclusive value={ show } onChange={ ( e, v ) => { if ( v ) { setShow( v ); setLimit( PAGE ); } } }>
						<ToggleButton value="all">{ __( 'All' ) }</ToggleButton>
						<ToggleButton value="changed">{ sprintf( __( 'Changed (%d)' ), changed ) }</ToggleButton>
						{ Object.keys( aiMade ).length > 0 && <ToggleButton value="ai">{ sprintf( __( 'AI-translated (%d)' ), Object.keys( aiMade ).length ) }</ToggleButton> }
						<ToggleButton value="admin">{ __( 'DineKit screens' ) }</ToggleButton>
						<ToggleButton value="site">{ __( 'Website & emails' ) }</ToggleButton>
						<ToggleButton value="sensitive">{ __( 'Allergens & legal' ) }</ToggleButton>
					</ToggleButtonGroup>
					<Typography sx={ { color: tokens.muted, fontSize: 13 } }>
						{ saving ? __( 'Saving…' ) : sprintf( __( '%1$d phrases · %2$d changed' ), catalog.length, changed ) }
					</Typography>
				</Stack>
			</Card>

			<Card sx={ { p: 0 } }>
				{ rows.slice( 0, limit ).map( ( r ) => {
					const mine = map[ r.text ] || '';
					const badPh = mine && placeholders( mine ) !== placeholders( r.text );
					return (
						<Box key={ r.text } sx={ { display: 'flex', gap: 2, alignItems: 'flex-start', px: 2.5, py: 1, borderBottom: `1px solid ${ tokens.border }` } }>
							<Box sx={ { flex: '1 1 0', minWidth: 0, pt: 0.75 } }>
								<Typography sx={ { fontSize: 13.5, color: tokens.ink, whiteSpace: 'pre-wrap', wordBreak: 'break-word' } }>{ r.text }</Typography>
								<Stack direction="row" spacing={ 0.75 } sx={ { mt: 0.5 } }>
									<Chip size="small" label={ 'admin' === r.where ? __( 'DineKit screens' ) : __( 'Website & emails' ) } />
									{ aiMade[ r.text ] && ! r.sensitive && <Chip size="small" label={ __( 'AI-translated' ) } /> }
									{ r.sensitive && <Chip size="small" color="warning" label={ aiMade[ r.text ] ? __( 'AI-translated allergen or legal text — please check it' ) : __( 'Allergens & legal — please double-check' ) } /> }
								</Stack>
							</Box>
							<Box sx={ { flex: '1 1 0', minWidth: 0 } }>
								<TextField
									size="small"
									fullWidth
									multiline={ r.text.length > 60 || r.text.includes( '\n' ) }
									value={ mine }
									placeholder={ r.text }
									onChange={ ( e ) => setOne( r, e.target.value ) }
									error={ !! badPh }
									helperText={ badPh ? sprintf( __( 'Keep these exactly: %s' ), placeholders( r.text ) ) : '' }
								/>
							</Box>
							<Tooltip title={ __( 'Back to the original' ) }>
								<span>
									<IconButton size="small" disabled={ ! mine } onClick={ () => setOne( r, '' ) } aria-label={ __( 'Back to the original' ) }>
										<UndoIcon fontSize="small" />
									</IconButton>
								</span>
							</Tooltip>
						</Box>
					);
				} ) }
				{ ! rows.length && (
					<Typography sx={ { p: 3, color: tokens.muted } }>{ __( 'No phrases match your search.' ) }</Typography>
				) }
				{ rows.length > limit && (
					<Box sx={ { p: 2, textAlign: 'center' } }>
						<Button onClick={ () => setLimit( limit + PAGE * 2 ) }>{ sprintf( __( 'Show more (%d left)' ), rows.length - limit ) }</Button>
					</Box>
				) }
			</Card>

			{ changed > 0 && (
				<Box sx={ { mt: 2, textAlign: 'right' } }>
					<Button color="error" onClick={ resetAll }>{ __( 'Put everything back to the original' ) }</Button>
				</Box>
			) }
		</Page>
	);
}
