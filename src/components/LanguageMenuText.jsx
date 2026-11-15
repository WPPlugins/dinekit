import React, { useEffect, useMemo, useRef, useState } from 'react';
import { Box, Stack, Typography, TextField, Button, Chip, CircularProgress, Alert, ToggleButton, ToggleButtonGroup } from '../ui';
import { tokens } from '../theme';
import { api } from '../api/client';
import { __, sprintf } from '../lib/i18n';
import { useToast } from './Toast';
import LanguageAi from './LanguageAi';

const PAGE = 50;

// The restaurant's own menu text (dishes, descriptions, sizes, options…) with
// its translation into one language. The original is never edited here.
export default function LanguageMenuText( { lang, kinds, hasKey, navigate, onProgress } ) {
	const toast = useToast();
	const [ rows, setRows ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ q, setQ ] = useState( '' );
	const [ show, setShow ] = useState( 'all' ); // all | new | review | check
	const [ kind, setKind ] = useState( '' );
	const [ limit, setLimit ] = useState( PAGE );
	const [ saving, setSaving ] = useState( false );
	const dirty = useRef( {} );
	const timer = useRef( null );

	// Rows from the server, keeping anything typed since the request went out.
	const take = ( list ) => setRows( ( list || [] ).map( ( r ) => ( Object.prototype.hasOwnProperty.call( dirty.current, r.id ) ? { ...r, t: dirty.current[ r.id ] } : r ) ) );

	useEffect( () => {
		setRows( null );
		setError( '' );
		dirty.current = {};
		api.getLanguageMenu( lang.code ).then( ( d ) => take( d.rows ) ).catch( ( e ) => setError( e.message ) );
		return () => clearTimeout( timer.current );
	}, [ lang.code ] ); // eslint-disable-line react-hooks/exhaustive-deps

	const flush = () => {
		const changes = dirty.current;
		if ( ! Object.keys( changes ).length ) {
			return;
		}
		dirty.current = {};
		setSaving( true );
		api.saveLanguageMenu( lang.code, changes )
			.then( ( d ) => {
				take( d.rows );
				onProgress();
			} )
			.catch( ( e ) => {
				dirty.current = { ...changes, ...dirty.current };
				toast.error( __( 'Couldn’t save your translation' ), e.message );
			} )
			.finally( () => setSaving( false ) );
	};

	const setOne = ( row, value ) => {
		dirty.current[ row.id ] = value;
		setRows( ( list ) => list.map( ( r ) => ( r.id === row.id ? { ...r, t: value } : r ) ) );
		clearTimeout( timer.current );
		timer.current = setTimeout( flush, 700 );
	};

	const counts = useMemo( () => {
		const c = { new: 0, review: 0, check: 0, done: 0 };
		( rows || [] ).forEach( ( r ) => {
			if ( r.t ) {
				c.done++;
			} else if ( 'review' === r.status ) {
				c.review++;
			} else {
				c.new++;
			}
			if ( r.sensitive ) {
				c.check++;
			}
		} );
		return c;
	}, [ rows ] );

	const visible = useMemo( () => {
		const needle = q.trim().toLowerCase();
		return ( rows || [] ).filter( ( r ) => {
			if ( kind && r.kind !== kind ) {
				return false;
			}
			if ( 'new' === show && ( r.t || 'review' === r.status ) ) {
				return false;
			}
			if ( 'review' === show && ( r.t || 'review' !== r.status ) ) {
				return false;
			}
			if ( 'check' === show && ! r.sensitive ) {
				return false;
			}
			if ( ! needle ) {
				return true;
			}
			return r.text.toLowerCase().includes( needle ) || String( r.t || '' ).toLowerCase().includes( needle );
		} );
	}, [ rows, q, show, kind ] );

	if ( error ) {
		return <Alert severity="error">{ error }</Alert>;
	}
	if ( ! rows ) {
		return <Box sx={ { display: 'flex', justifyContent: 'center', py: 6 } }><CircularProgress /></Box>;
	}
	if ( ! rows.length ) {
		return <Typography sx={ { color: tokens.muted, py: 3 } }>{ __( 'There is nothing on your menu to translate yet. Add dishes in the Menu Builder and they will appear here.' ) }</Typography>;
	}

	// What an AI run would send: never text typed by hand.
	const missing = rows.filter( ( r ) => ! r.t ).map( ( r ) => r.id );
	const redo = rows.filter( ( r ) => ! r.t || r.ai ).map( ( r ) => r.id );

	return (
		<Box data-dk="lang-menu">
			<Stack direction="row" spacing={ 2 } alignItems="center" flexWrap="wrap" useFlexGap>
				<TextField
					size="small"
					value={ q }
					onChange={ ( e ) => { setQ( e.target.value ); setLimit( PAGE ); } }
					placeholder={ __( 'Search your menu or a translation…' ) }
					sx={ { flex: '1 1 220px' } }
				/>
				<TextField select size="small" value={ kind } onChange={ ( e ) => { setKind( e.target.value ); setLimit( PAGE ); } } sx={ { flex: '0 1 220px' } } aria-label={ __( 'Type of text' ) }>
					<option value="">{ __( 'Every type of text' ) }</option>
					{ Object.keys( kinds || {} ).map( ( k ) => <option key={ k } value={ k }>{ kinds[ k ] }</option> ) }
				</TextField>
				<ToggleButtonGroup size="small" exclusive value={ show } onChange={ ( e, v ) => { if ( v ) { setShow( v ); setLimit( PAGE ); } } }>
					<ToggleButton value="all">{ sprintf( __( 'All (%d)' ), rows.length ) }</ToggleButton>
					<ToggleButton value="new" data-dk="lang-filter-new">{ sprintf( __( 'Untranslated (%d)' ), counts.new ) }</ToggleButton>
					<ToggleButton value="review" data-dk="lang-filter-review">{ sprintf( __( 'Needs review (%d)' ), counts.review ) }</ToggleButton>
					<ToggleButton value="check">{ sprintf( __( 'Allergens & dietary (%d)' ), counts.check ) }</ToggleButton>
				</ToggleButtonGroup>
				<Typography sx={ { color: tokens.muted, fontSize: 13 } } data-dk="lang-menu-count">
					{ saving ? __( 'Saving…' ) : sprintf( __( '%1$d of %2$d translated' ), counts.done, rows.length ) }
				</Typography>
			</Stack>

			<LanguageAi
				lang={ lang }
				what="menu"
				hasKey={ hasKey }
				missing={ missing }
				redo={ redo }
				navigate={ navigate }
				onResult={ ( d ) => { take( d.rows ); onProgress(); } }
			/>

			<Box sx={ { mt: 2, borderTop: `1px solid ${ tokens.border }` } }>
				{ visible.slice( 0, limit ).map( ( r ) => (
					<Box key={ r.id } data-dk="lang-row" data-status={ r.t ? 'done' : r.status } sx={ { display: 'flex', gap: 2, alignItems: 'flex-start', py: 1.25, borderBottom: `1px solid ${ tokens.border }`, flexWrap: { xs: 'wrap', md: 'nowrap' } } }>
						<Box sx={ { flex: '1 1 260px', minWidth: 0, pt: 0.75 } }>
							<Typography sx={ { fontSize: 13.5, color: tokens.ink, whiteSpace: 'pre-wrap', wordBreak: 'break-word' } }>{ r.text }</Typography>
							<Stack direction="row" spacing={ 0.75 } flexWrap="wrap" useFlexGap sx={ { mt: 0.5 } }>
								<Chip size="small" label={ r.uses > 1 ? sprintf( __( '%1$s · used %2$d times' ), r.where, r.uses ) : r.where } />
								{ ! r.t && 'review' === r.status && <Chip size="small" color="warning" label={ __( 'Needs review — the original was changed' ) } /> }
								{ r.t && r.ai && ! r.sensitive && <Chip size="small" label={ __( 'AI-translated' ) } /> }
								{ r.sensitive && <Chip size="small" color="warning" label={ r.t && r.ai ? __( 'AI-translated allergen or dietary text — please check it' ) : __( 'Allergens & dietary — please double-check' ) } /> }
							</Stack>
						</Box>
						<Box sx={ { flex: '1 1 260px', minWidth: 0 } }>
							<TextField
								size="small"
								fullWidth
								multiline={ 'desc' === r.kind || r.text.length > 60 }
								value={ r.t || '' }
								placeholder={ sprintf( __( 'Shown to guests as: %s' ), r.text ) }
								onChange={ ( e ) => setOne( r, e.target.value ) }
								inputProps={ { lang: lang.code, 'aria-label': sprintf( __( 'Translation of %s' ), r.text ) } }
							/>
							{ ! r.t && 'review' === r.status && r.prev && (
								<Stack direction="row" spacing={ 1 } alignItems="center" flexWrap="wrap" useFlexGap sx={ { mt: 0.75 } }>
									<Typography sx={ { fontSize: 12.5, color: tokens.muted, flex: '1 1 200px', minWidth: 0 } }>
										{ sprintf( __( 'Before the change, “%1$s” was translated as “%2$s”.' ), r.prevOf, r.prev ) }
									</Typography>
									<Button size="small" data-dk="lang-use-prev" onClick={ () => setOne( r, r.prev ) }>{ __( 'Use it again' ) }</Button>
								</Stack>
							) }
						</Box>
					</Box>
				) ) }
				{ ! visible.length && <Typography sx={ { p: 3, color: tokens.muted } }>{ __( 'Nothing matches. Try another filter or search.' ) }</Typography> }
				{ visible.length > limit && (
					<Box sx={ { p: 2, textAlign: 'center' } }>
						<Button onClick={ () => setLimit( limit + PAGE * 2 ) }>{ sprintf( __( 'Show more (%d left)' ), visible.length - limit ) }</Button>
					</Box>
				) }
			</Box>
		</Box>
	);
}
