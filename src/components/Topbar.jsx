import React, { useState } from 'react';
import { Box, Typography, Stack, Button, IconButton, Tooltip, Menu, MenuItem, ListItemIcon } from '../ui';
import AddIcon from '@mui/icons-material/Add';
import EventSeatIcon from '@mui/icons-material/EventSeat';
import PeopleAltIcon from '@mui/icons-material/PeopleAlt';
import RestaurantMenuIcon from '@mui/icons-material/RestaurantMenu';
import CelebrationIcon from '@mui/icons-material/Celebration';
import LanguageIcon from '@mui/icons-material/Language';
import CheckIcon from '@mui/icons-material/Check';
import { tokens } from '../theme';
import { __ } from '../lib/i18n';
import { api } from '../api/client';
import NotificationCenter from './NotificationCenter';
import SavePill from './ui/SavePill';

export default function Topbar( { saveStatus, title, navigate, businessType, onQuick } ) {
	const [ anchor, setAnchor ] = useState( null );
	// My own screens' language (Languages). Shown only when the restaurant has
	// added languages; choosing one reloads so every screen picks it up.
	const [ langAnchor, setLangAnchor ] = useState( null );
	const uiLanguages = ( window.DINEKIT && window.DINEKIT.uiLanguages ) || [];
	const uiLanguage = ( window.DINEKIT && window.DINEKIT.uiLanguage ) || '';
	const chooseLanguage = ( code ) => {
		setLangAnchor( null );
		if ( code === uiLanguage ) {
			return;
		}
		api.setMyLanguage( code ).then( () => window.location.reload() ).catch( () => {} );
	};
	const langChoices = [
		{ code: '', label: __( 'The restaurant’s choice' ) },
		{ code: '_main', label: __( 'The restaurant’s main wording' ) },
		...uiLanguages.map( ( l ) => ( { code: l.code, label: l.name } ) ),
	];

	// Quick captures (a phone booking, a walk-in) pop up over the CURRENT
	// screen — no navigation, no lost place. Authoring work (a dish, an
	// event) still goes to its screen: that's a sit-down job, not a capture.
	const quick = [
		businessType !== 'takeaway' && { label: __( 'New booking' ), icon: <EventSeatIcon fontSize="small" />, popup: 'booking' },
		businessType !== 'takeaway' && { label: __( 'Seat a walk-in' ), icon: <PeopleAltIcon fontSize="small" />, popup: 'walkin' },
		{ label: __( 'New dish' ), icon: <RestaurantMenuIcon fontSize="small" />, view: 'builder' },
		{ label: __( 'New event' ), icon: <CelebrationIcon fontSize="small" />, view: 'events' },
	].filter( Boolean );

	return (
		<Box
			sx={ {
				height: 58,
				flexShrink: 0,
				bgcolor: tokens.surface,
				borderBottom: `1px solid ${ tokens.border }`,
				display: 'flex',
				alignItems: 'center',
				justifyContent: 'space-between',
				px: { xs: 2, sm: 3, md: 4 },
				position: 'sticky',
				// WP's adminbar is 46px tall below 782px, 32px above it.
				top: { xs: 46, sm: 32 },
				zIndex: 5,
			} }
		>
			<Typography sx={ { fontSize: 15, fontWeight: 650, letterSpacing: '-0.014em', color: tokens.ink } }>
				{ title || __( 'Home' ) }
			</Typography>

			<Stack direction="row" spacing={ 1.5 } alignItems="center" sx={ { minWidth: 0, flexShrink: 1 } }>
				{ /* Save status pill */ }
				<SavePill status={ saveStatus } />

				{ /* Notification center — actionable items, on every screen */ }
				<NotificationCenter navigate={ navigate } />

				{ uiLanguages.length > 0 && (
					<>
						<Tooltip title={ __( 'Language of my screens' ) }>
							<IconButton size="small" data-dk="my-language" onClick={ ( e ) => setLangAnchor( e.currentTarget ) } aria-label={ __( 'Language of my screens' ) }>
								<LanguageIcon fontSize="small" />
							</IconButton>
						</Tooltip>
						<Menu
							anchorEl={ langAnchor }
							open={ !! langAnchor }
							onClose={ () => setLangAnchor( null ) }
							anchorOrigin={ { vertical: 'bottom', horizontal: 'right' } }
							transformOrigin={ { vertical: 'top', horizontal: 'right' } }
						>
							{ langChoices.map( ( c ) => (
								<MenuItem key={ c.code || 'default' } data-dk-lang={ c.code || 'default' } onClick={ () => chooseLanguage( c.code ) } sx={ { fontSize: 13.5, fontWeight: 500, minWidth: 210 } }>
									<ListItemIcon sx={ { color: tokens.muted, minWidth: '30px !important' } }>{ c.code === uiLanguage ? <CheckIcon fontSize="small" /> : null }</ListItemIcon>
									{ c.label }
								</MenuItem>
							) ) }
						</Menu>
					</>
				) }

				{ /* Global quick-create */ }
				<Button
					variant="contained"
					size="small"
					startIcon={ <AddIcon sx={ { fontSize: 16 } } /> }
					onClick={ ( e ) => setAnchor( e.currentTarget ) }
					sx={ { minHeight: 32, px: 1.5, fontSize: 13 } }
				>
					{ __( 'New' ) }
				</Button>
				<Menu
					anchorEl={ anchor }
					open={ !! anchor }
					onClose={ () => setAnchor( null ) }
					anchorOrigin={ { vertical: 'bottom', horizontal: 'right' } }
					transformOrigin={ { vertical: 'top', horizontal: 'right' } }
				>
					{ quick.map( ( q ) => (
						<MenuItem
							key={ q.label }
							onClick={ () => {
								setAnchor( null );
								if ( q.popup ) {
									onQuick && onQuick( q.popup );
								} else {
									navigate && navigate( q.view );
								}
							} }
							sx={ { fontSize: 13.5, fontWeight: 500, minWidth: 170 } }
						>
							<ListItemIcon sx={ { color: tokens.muted, minWidth: '30px !important' } }>{ q.icon }</ListItemIcon>
							{ q.label }
						</MenuItem>
					) ) }
				</Menu>
			</Stack>
		</Box>
	);
}
