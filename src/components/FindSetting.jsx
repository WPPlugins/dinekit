import React, { useMemo, useRef, useState } from 'react';
import { Box, Typography, IconButton, Tooltip, Menu } from '../ui';
import SearchIcon from '@mui/icons-material/Search';
import { tokens } from '../theme';
import { __ } from '../lib/i18n';
import { settingsIndex } from '../lib/settingsIndex';
import { requestFind, searchSettings } from '../lib/findSetting';

// Top bar: "Find a setting". Type what you are looking for ("delivery",
// "badge colour", "tips") and go straight to it.
export default function FindSetting( { navigate } ) {
	const [ anchor, setAnchor ] = useState( null );
	const [ q, setQ ] = useState( '' );
	const input = useRef( null );
	const caps = ( window.DINEKIT && window.DINEKIT.caps ) || null;
	const list = useMemo( () => settingsIndex().filter( ( s ) => ! caps || ! s.perm || caps[ s.perm ] ), [ caps ] );
	const hits = searchSettings( list, q );

	const go = ( s ) => {
		setAnchor( null );
		setQ( '' );
		navigate && navigate( s.view );
		requestFind( s );
	};

	return (
		<>
			<Tooltip title={ __( 'Find a setting' ) }>
				<IconButton size="small" data-dk="find-setting" aria-label={ __( 'Find a setting' ) } onClick={ ( e ) => setAnchor( e.currentTarget ) }>
					<SearchIcon fontSize="small" />
				</IconButton>
			</Tooltip>
			<Menu
				open={ !! anchor }
				anchorEl={ anchor }
				onClose={ () => setAnchor( null ) }
				anchorOrigin={ { vertical: 'bottom', horizontal: 'right' } }
				transformOrigin={ { vertical: 'top', horizontal: 'right' } }
			>
				<Box component="li" role="none" sx={ { p: 1.5, width: 340, maxWidth: '92vw', listStyle: 'none' } }>
					<Box
						component="input"
						ref={ input }
						autoFocus
						type="search"
						data-dk="find-setting-input"
						placeholder={ __( 'What are you looking for?' ) }
						aria-label={ __( 'Find a setting' ) }
						value={ q }
						onChange={ ( e ) => setQ( e.target.value ) }
						onKeyDown={ ( e ) => {
							if ( 'Enter' === e.key && hits[ 0 ] ) {
								go( hits[ 0 ] );
							}
						} }
						sx={ { width: '100%', boxSizing: 'border-box', px: 1.25, py: 1, border: `1px solid ${ tokens.border2 }`, borderRadius: 1.5, fontSize: 14, fontFamily: 'inherit', outline: 'none' } }
					/>
					<Box sx={ { mt: 1, maxHeight: 360, overflowY: 'auto' } }>
						{ '' === q.trim() && (
							<Typography sx={ { fontSize: 12.5, color: tokens.muted, px: 0.5, py: 0.5 } }>
								{ __( 'For example: delivery, tips, badge colour, waitlist, loyalty.' ) }
							</Typography>
						) }
						{ '' !== q.trim() && 0 === hits.length && (
							<Typography sx={ { fontSize: 12.5, color: tokens.muted, px: 0.5, py: 0.5 } }>
								{ __( 'Nothing found. Try another word, or ask us on the Support screen.' ) }
							</Typography>
						) }
						{ hits.map( ( s ) => (
							<Box
								key={ s.where + s.title }
								component="button"
								type="button"
								data-dk="find-setting-hit"
								onClick={ () => go( s ) }
								sx={ { display: 'block', width: '100%', textAlign: 'left', border: 0, bgcolor: 'transparent', borderRadius: 1.5, px: 1, py: 0.75, cursor: 'pointer', fontFamily: 'inherit', '&:hover, &:focus-visible': { bgcolor: tokens.soft } } }
							>
								<Typography sx={ { fontSize: 13.5, fontWeight: 650, color: tokens.ink } }>{ s.title }</Typography>
								<Typography sx={ { fontSize: 12, color: tokens.muted } }>{ s.where }</Typography>
							</Box>
						) ) }
					</Box>
				</Box>
			</Menu>
		</>
	);
}
