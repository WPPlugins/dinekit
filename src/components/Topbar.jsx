import React, { useState } from 'react';
import { Box, Typography, Stack, Button, IconButton, Tooltip, Menu, MenuItem, ListItemIcon } from '../ui';
import AddIcon from '@mui/icons-material/Add';
import EventSeatIcon from '@mui/icons-material/EventSeat';
import PeopleAltIcon from '@mui/icons-material/PeopleAlt';
import RestaurantMenuIcon from '@mui/icons-material/RestaurantMenu';
import CelebrationIcon from '@mui/icons-material/Celebration';
import LanguageIcon from '@mui/icons-material/Language';
import CheckIcon from '@mui/icons-material/Check';
import LogoutIcon from '@mui/icons-material/Logout';
import { tokens } from '../theme';
import { __, sprintf } from '../lib/i18n';
import { api } from '../api/client';
import NotificationCenter from './NotificationCenter';
import FindSetting from './FindSetting';
import SavePill from './ui/SavePill';

export default function Topbar( { saveStatus, title, navigate, businessType, onQuick } ) {
	const [ anchor, setAnchor ] = useState( null );
	// The installed app: who is signed in on this device, and the way out. A
	// shared tablet must never leave the next person working under the last
	// person's name. (Inside wp-admin the WordPress bar already does this.)
	const [ meAnchor, setMeAnchor ] = useState( null );
	const me = ( window.DINEKIT && window.DINEKIT.user ) || null;
	const logoutUrl = ( window.DINEKIT && window.DINEKIT.logoutUrl ) || '';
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
			<Typography sx={ { fontSize: 15, fontWeight: 650, letterSpacing: '-0.014em', color: tokens.ink, minWidth: 0, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap', mr: 1 } }>
				{ title || __( 'Home' ) }
			</Typography>

			<Stack direction="row" spacing={ 1.5 } alignItems="center" sx={ { minWidth: 0, flexShrink: 1 } }>
				{ /* Save status pill */ }
				<SavePill status={ saveStatus } />

				{ /* Find a setting: type a word, go straight to it */ }
				<FindSetting navigate={ navigate } />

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
					data-dk="topbar-new"
					aria-label={ __( 'Create new' ) }
					sx={ { minHeight: 32, px: { xs: 1, sm: 1.5 }, fontSize: 13, flexShrink: 0 } }
				>
					{ /* On a phone only the + shows, so the bar fits. */ }
					<Box component="span" sx={ { display: { xs: 'none', sm: 'inline' } } }>{ __( 'Create new' ) }</Box>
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

				{ me && me.name && logoutUrl && (
					<>
						<Tooltip title={ sprintf( __( 'Signed in as %s' ), me.name ) }>
							<Box
								component="button"
								type="button"
								data-dk="app-account"
								aria-label={ sprintf( __( 'Signed in as %s' ), me.name ) }
								onClick={ ( e ) => setMeAnchor( e.currentTarget ) }
								sx={ { display: 'flex', alignItems: 'center', gap: 1, border: `1px solid ${ tokens.border }`, bgcolor: '#fff', borderRadius: '999px', height: 32, pl: '3px', pr: 1.5, cursor: 'pointer', font: 'inherit', color: tokens.ink, maxWidth: 190, flexShrink: 0, '&:hover': { bgcolor: tokens.soft } } }
							>
								<Box sx={ { width: 24, height: 24, borderRadius: '50%', flexShrink: 0, display: 'flex', alignItems: 'center', justifyContent: 'center', bgcolor: tokens.accentSoft, color: tokens.accentDark, fontSize: 12, fontWeight: 700 } } aria-hidden="true">
									{ String( me.name ).trim().charAt( 0 ).toUpperCase() }
								</Box>
								<Box component="span" data-dk="app-user-name" sx={ { fontSize: 13, fontWeight: 600, whiteSpace: 'nowrap', overflow: 'hidden', textOverflow: 'ellipsis' } }>{ me.name }</Box>
							</Box>
						</Tooltip>
						<Menu
							anchorEl={ meAnchor }
							open={ !! meAnchor }
							onClose={ () => setMeAnchor( null ) }
							anchorOrigin={ { vertical: 'bottom', horizontal: 'right' } }
							transformOrigin={ { vertical: 'top', horizontal: 'right' } }
						>
							<Box sx={ { px: 2, pt: 1, pb: 1, minWidth: 210 } } data-dk="app-account-menu">
								<Typography sx={ { fontSize: 13.5, fontWeight: 650, color: tokens.ink } }>{ me.name }</Typography>
								{ me.role && <Typography sx={ { fontSize: 12, color: tokens.muted } }>{ me.role }</Typography> }
							</Box>
							<MenuItem data-dk="app-sign-out" onClick={ () => window.location.assign( logoutUrl ) } sx={ { fontSize: 13.5, fontWeight: 500 } }>
								<ListItemIcon sx={ { color: tokens.muted, minWidth: '30px !important' } }><LogoutIcon fontSize="small" /></ListItemIcon>
								{ __( 'Sign out' ) }
							</MenuItem>
						</Menu>
					</>
				) }
			</Stack>
		</Box>
	);
}
