import React, { useEffect, useMemo, useRef, useState } from 'react';
import { Box, Stack, Typography, TextField, Button, Chip, CircularProgress, Alert, ToggleButton, ToggleButtonGroup } from '../ui';
import { tokens } from '../theme';
import { api } from '../api/client';
import { __, sprintf } from '../lib/i18n';
import { useToast } from './Toast';
import LanguageAi from './LanguageAi';

const PAGE = 50;

// Same rule as the server (includes/wording.php placeholders()).
const placeholders = ( t ) => ( String( t ).match( /%(?:\d+\$)?[sdfu]|\{[a-z_]+\}/g ) || [] ).sort().join( ' ' );

// DineKit's own text (buttons, messages, allergen names) in one extra language.
// The Wording screen stays the restaurant's main wording; this is a second set
// shown to guests, or staff, who choose this language.
export default function LanguageOwnText( { lang, hasKey, navigate, onProgress } ) {
	const toast = useToast();
	const [ catalog, setCatalog ] = useState( null );
	const [ map, setMap ] = useState( {} );
	const [ aiMade, setAiMade ] = useState( {} );
	const [ fallback, setFallback ] = useState( {} );
	const [ error, setError ] = useState( '' );
	const [ q, setQ ] = useState( '' );
	const [ show, setShow ] = useState( 'site' ); // site | admin | missing | sensitive
	const [ limit, setLimit ] = useState( PAGE );
	const [ saving, setSaving ] = useState( false );
	const timer = useRef( null );

	useEffect( () => {
		setCatalog( null );
		setError( '' );
		api.getLanguageText( lang.code )
			.then( ( d ) => {
				setCatalog( ( d.catalog || [] ).slice().sort( ( a, b ) => a.text.toLowerCase().localeCompare( b.text.toLowerCase() ) ) );
				setMap( { ...( d.overrides || {} ) } );
				setAiMade( { ...( d.aiMade || {} ) } );
				setFallback( { ...( d.fallback || {} ) } );
			} )
			.catch( ( e ) => setError( e.message ) );
		return () => clearTimeout( timer.current );
	}, [ lang.code ] );

	const save = ( next ) => {
		setSaving( true );
		return api.saveLanguageText( lang.code, next )
			.then( ( d ) => {
				setMap( { ...( d.overrides || {} ) } );
				setAiMade( { ...( d.aiMade || {} ) } );
				onProgress();
				if ( d.rejected && d.rejected.length ) {
					toast.error(
						__( 'Some changes were not saved' ),
						sprintf( __( '%d phrase(s) lost a placeholder such as %%s or {name}. Keep those exactly as they are.' ), d.rejected.length )
					);
				}
			} )
			.catch( ( e ) => toast.error( __( 'Couldn’t save your translation' ), e.message ) )
			.finally( () => setSaving( false ) );
	};

	const setOne = ( row, value ) => {
		const next = { ...map };
		if ( '' === value.trim() ) {
			delete next[ row.text ];
		} else {
			next[ row.text ] = value;
		}
		setMap( next );
		clearTimeout( timer.current );
		// Don't save a half-typed placeholder — wait until it matches again.
		if ( value.trim() && placeholders( value ) !== placeholders( row.text ) ) {
			return;
		}
		timer.current = setTimeout( () => save( next ), 700 );
	};

	const rows = useMemo( () => {
		const needle = q.trim().toLowerCase();
		return ( catalog || [] ).filter( ( r ) => {
			if ( ( 'site' === show || 'admin' === show ) && r.where !== show ) {
				return false;
			}
			if ( 'missing' === show && ( map[ r.text ] || 'site' !== r.where ) ) {
				return false;
			}
			if ( 'missing-admin' === show && ( map[ r.text ] || 'admin' !== r.where ) ) {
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
	}, [ catalog, map, q, show ] );

	if ( error ) {
		return <Alert severity="error">{ error }</Alert>;
	}
	if ( ! catalog ) {
		return <Box sx={ { display: 'flex', justifyContent: 'center', py: 6 } }><CircularProgress /></Box>;
	}

	const guest = catalog.filter( ( r ) => 'site' === r.where );
	const guestDone = guest.filter( ( r ) => map[ r.text ] ).length;
	const staff = catalog.filter( ( r ) => 'admin' === r.where );
	const staffDone = staff.filter( ( r ) => map[ r.text ] ).length;
	// What an AI run would send: the text guests see first, never hand-typed text.
	let scope = guest;
	if ( 'admin' === show ) {
		scope = catalog;
	} else if ( 'missing-admin' === show ) {
		scope = staff;
	}
	const missing = scope.filter( ( r ) => ! map[ r.text ] ).map( ( r ) => r.text );
	const redo = scope.filter( ( r ) => ! map[ r.text ] || aiMade[ r.text ] ).map( ( r ) => r.text );

	return (
		<Box data-dk="lang-text">
			<Typography sx={ { color: tokens.muted, fontSize: 13, mb: 2 } }>
				{ lang.builtin
					? __( 'DineKit is written in English, so this language already works: guests who choose it see DineKit’s own English for buttons, messages and allergen names. Fill in a phrase only where you want different words.' )
					: __( 'Buttons, messages and allergen names for guests who choose this language. A phrase you leave empty is shown in your main wording (the Wording screen).' ) }
			</Typography>
			<Stack direction="row" spacing={ 2 } alignItems="center" flexWrap="wrap" useFlexGap>
				<TextField
					size="small"
					value={ q }
					onChange={ ( e ) => { setQ( e.target.value ); setLimit( PAGE ); } }
					placeholder={ __( 'Search for a word or phrase…' ) }
					sx={ { flex: '1 1 220px' } }
				/>
				<ToggleButtonGroup size="small" exclusive value={ show } onChange={ ( e, v ) => { if ( v ) { setShow( v ); setLimit( PAGE ); } } }>
					<ToggleButton value="site">{ __( 'Guest pages & emails' ) }</ToggleButton>
					<ToggleButton value="missing">{ sprintf( __( 'Guest untranslated (%d)' ), guest.length - guestDone ) }</ToggleButton>
					<ToggleButton value="sensitive">{ __( 'Allergens & legal' ) }</ToggleButton>
					<ToggleButton value="admin">{ __( 'Staff screens' ) }</ToggleButton>
					{ ! lang.builtin && <ToggleButton value="missing-admin" data-dk="lang-staff-missing">{ sprintf( __( 'Staff untranslated (%d)' ), staff.length - staffDone ) }</ToggleButton> }
				</ToggleButtonGroup>
				<Typography sx={ { color: tokens.muted, fontSize: 13 } }>
					{ saving ? __( 'Saving…' ) : ( 'admin' === show || 'missing-admin' === show ? sprintf( __( '%1$d of %2$d staff phrases translated' ), staffDone, staff.length ) : sprintf( __( '%1$d of %2$d guest phrases translated' ), guestDone, guest.length ) ) }
				</Typography>
			</Stack>

			{ ! lang.builtin && (
				<LanguageAi
					lang={ lang }
					what="text"
					hasKey={ hasKey }
					missing={ missing }
					redo={ redo }
					navigate={ navigate }
					onResult={ ( d ) => {
						setMap( { ...( d.overrides || {} ) } );
						setAiMade( { ...( d.aiMade || {} ) } );
						onProgress();
					} }
				/>
			) }

			<Box sx={ { mt: 2, borderTop: `1px solid ${ tokens.border }` } }>
				{ rows.slice( 0, limit ).map( ( r ) => {
					const mine = map[ r.text ] || '';
					const badPh = mine && placeholders( mine ) !== placeholders( r.text );
					const shown = fallback[ r.text ] || r.text;
					return (
						<Box key={ r.text } data-dk="lang-text-row" sx={ { display: 'flex', gap: 2, alignItems: 'flex-start', py: 1.25, borderBottom: `1px solid ${ tokens.border }`, flexWrap: { xs: 'wrap', md: 'nowrap' } } }>
							<Box sx={ { flex: '1 1 260px', minWidth: 0, pt: 0.75 } }>
								<Typography sx={ { fontSize: 13.5, color: tokens.ink, whiteSpace: 'pre-wrap', wordBreak: 'break-word' } }>{ r.text }</Typography>
								<Stack direction="row" spacing={ 0.75 } flexWrap="wrap" useFlexGap sx={ { mt: 0.5 } }>
									{ aiMade[ r.text ] && ! r.sensitive && <Chip size="small" label={ __( 'AI-translated' ) } /> }
									{ r.sensitive && <Chip size="small" color="warning" label={ aiMade[ r.text ] ? __( 'AI-translated allergen or legal text — please check it' ) : __( 'Allergens & legal — please double-check' ) } /> }
								</Stack>
							</Box>
							<Box sx={ { flex: '1 1 260px', minWidth: 0 } }>
								<TextField
									size="small"
									fullWidth
									multiline={ r.text.length > 60 || r.text.includes( '\n' ) }
									value={ mine }
									placeholder={ sprintf( __( 'Shown to guests as: %s' ), shown ) }
									onChange={ ( e ) => setOne( r, e.target.value ) }
									error={ !! badPh }
									helperText={ badPh ? sprintf( __( 'Keep these exactly: %s' ), placeholders( r.text ) ) : '' }
									inputProps={ { lang: lang.code } }
								/>
							</Box>
						</Box>
					);
				} ) }
				{ ! rows.length && <Typography sx={ { p: 3, color: tokens.muted } }>{ __( 'Nothing matches. Try another filter or search.' ) }</Typography> }
				{ rows.length > limit && (
					<Box sx={ { p: 2, textAlign: 'center' } }>
						<Button onClick={ () => setLimit( limit + PAGE * 2 ) }>{ sprintf( __( 'Show more (%d left)' ), rows.length - limit ) }</Button>
					</Box>
				) }
			</Box>
		</Box>
	);
}
