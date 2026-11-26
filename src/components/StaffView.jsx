import React, { useEffect, useState } from 'react';
import {
	Box,
	Stack,
	Typography,
	Button,
	IconButton,
	TextField,
	MenuItem,
	Switch,
	Chip,
	Drawer,
	Tooltip,
	ToggleButton,
	ToggleButtonGroup,
	CircularProgress,
} from '../ui';
import AddIcon from '@mui/icons-material/Add';
import DeleteOutlineIcon from '@mui/icons-material/DeleteOutline';
import CloseIcon from '@mui/icons-material/Close';
import BadgeIcon from '@mui/icons-material/Badge';
import { tokens } from '../theme';
import { api } from '../api/client';
import { money, currencySymbol } from '../lib/l10n';
import Page from './ui/Page';
import PageHeader from './ui/PageHeader';
import EmptyState from './ui/EmptyState';
import Card from './ui/Card';
import ConfirmDialog from './ui/ConfirmDialog';
import SavePill from './ui/SavePill';
import { saveBus } from '../lib/saveBus';
import { ListSkeleton } from './ui/Skeletons';
import PageTour from './PageTour';
import StaffRota from './StaffRota';
import StaffHoliday from './StaffHoliday';
import StaffDashboard from './StaffDashboard';
import useHashTab from '../lib/useHashTab';
import { __, _n, sprintf, tx } from '../lib/i18n';

export default function StaffView() {
	const [ staff, setStaff ] = useState( [] );
	const [ roles, setRoles ] = useState( [] );
	const [ loading, setLoading ] = useState( true );
	const [ editing, setEditing ] = useState( null ); // staff object being edited, or null.
	// The tab lives in the URL (#/staff/rota) so a refresh, a bookmark or a
	// shared link lands on the same tab instead of snapping back to People.
	const [ tab, setTab ] = useHashTab( 'staff', [ 'people', 'rota', 'holiday', 'dashboard' ], 'people' );
	const [ confirmRemove, setConfirmRemove ] = useState( null ); // staff member pending removal.

	useEffect( () => {
		Promise.all( [ api.getStaff(), api.getStaffSettings() ] )
			.then( ( [ list, s ] ) => {
				setStaff( list || [] );
				setRoles( ( s && s.roles ) || [] );
			} )
			.finally( () => setLoading( false ) );
	}, [] );

	const roleLabel = ( key ) => ( roles.find( ( r ) => r.key === key ) || {} ).label || key;

	const addStaff = async () => {
		const m = await api.createStaff( { name: '' } );
		setStaff( ( s ) => [ ...s, m ] );
		setEditing( m );
	};
	const patch = ( id, p ) => {
		setStaff( ( s ) => s.map( ( m ) => ( m.id === id ? { ...m, ...p } : m ) ) );
		if ( editing && editing.id === id ) {
			setEditing( ( e ) => ( { ...e, ...p } ) );
		}
		api.updateStaff( id, p );
	};

	// The drawer autosaves every change; the pill + Save & close say so —
	// silent saving reads as "did it take?" to anyone new to it.
	const [ saveStatus, setSaveStatus ] = useState( 'idle' );
	useEffect( () => saveBus.subscribe( setSaveStatus ), [] );
	const remove = async ( id ) => {
		await api.deleteStaff( id );
		setStaff( ( s ) => s.filter( ( m ) => m.id !== id ) );
		setEditing( null );
	};
	// Give / link / remove a WP login for a staff member (owner only).
	const owner = !! ( window.DINEKIT && window.DINEKIT.caps && window.DINEKIT.caps.owner );
	const [ loginBusy, setLoginBusy ] = useState( false );
	// Set when "Give login access" finds the email already has a login.
	const [ linkOffer, setLinkOffer ] = useState( '' );
	const [ loginError, setLoginError ] = useState( '' );
	const setLogin = async ( data ) => {
		setLoginBusy( true );
		setLoginError( '' );
		try {
			const m = await api.staffLogin( editing.id, data );
			setStaff( ( s ) => s.map( ( x ) => ( x.id === m.id ? m : x ) ) );
			setEditing( m );
			setLinkOffer( '' );
		} catch ( e ) {
			if ( 'dinekit_email_used' === e.code ) {
				setLinkOffer( data.email );
			} else {
				setLoginError( e.message || __( 'Could not update login access.' ) );
			}
		} finally {
			setLoginBusy( false );
		}
	};

	if ( loading ) {
		return <Page><ListSkeleton rows={ 5 } /></Page>;
	}

	return (
		<Page>
			<PageHeader
				title={ __( 'Staff' ) }
				subtitle={ __( 'Your team, their roles and rotas — plus a live view of whether you\'re staffed for the day.' ) }
				actions={
					<Button variant="contained" startIcon={ <AddIcon /> } onClick={ addStaff }>
						{ __( 'Add team member' ) }
					</Button>
				}
			/>

			<PageTour
				id="staff"
				title={ __( 'Build your team' ) }
				points={ [
					__( 'Add each team member with their role, pay rate and holiday allowance.' ),
					__( 'The rota and the “are we staffed?” dashboard are built from these people.' ),
					__( 'DineKit tracks rota + holiday and exports timesheets — it doesn’t run PAYE payroll (that’s specialist software).' ),
				] }
			/>

			<ToggleButtonGroup exclusive size="small" value={ tab } onChange={ ( e, v ) => v && setTab( v ) } sx={ { mb: 2 } }>
				<ToggleButton value="people">{ __( 'People' ) }</ToggleButton>
				<ToggleButton value="rota">{ __( 'Rota' ) }</ToggleButton>
				<ToggleButton value="holiday">{ __( 'Holiday' ) }</ToggleButton>
				<ToggleButton value="dashboard">{ __( 'Dashboard' ) }</ToggleButton>
			</ToggleButtonGroup>

			{ tab === 'rota' && <StaffRota staff={ staff } roles={ roles } /> }
			{ tab === 'holiday' && <StaffHoliday staff={ staff } /> }
			{ tab === 'dashboard' && <StaffDashboard /> }

			{ tab === 'people' && ( staff.length === 0 ? (
				<EmptyState
					icon={ <BadgeIcon /> }
					title={ __( 'No team members yet' ) }
					description={ __( 'Add your servers, chefs and managers to start building rotas and tracking holiday.' ) }
					action={ <Button variant="contained" startIcon={ <AddIcon /> } onClick={ addStaff }>{ __( 'Add team member' ) }</Button> }
				/>
			) : (
				<Stack spacing={ 1 }>
					{ staff.map( ( m ) => (
						<Card key={ m.id } hover onClick={ () => setEditing( m ) } sx={ { p: 1.5, cursor: 'pointer', opacity: m.active ? 1 : 0.6 } }>
							<Stack direction="row" alignItems="center" spacing={ 1.5 }>
								<Box sx={ { width: 12, height: 12, borderRadius: '50%', bgcolor: m.color, flexShrink: 0 } } />
								<Box sx={ { flex: 1, minWidth: 0 } }>
									<Typography sx={ { fontWeight: 650, fontSize: 14, color: tokens.ink } } noWrap>
										{ m.name || __( 'Unnamed' ) }{ ! m.active && __( ' · inactive' ) }
									</Typography>
									<Typography sx={ { fontSize: 12.5, color: tokens.muted } } noWrap>
										{ roleLabel( m.role ) } · { m.area === 'boh' ? __( 'Back of house' ) : m.area === 'foh' ? __( 'Front of house' ) : __( 'Both' ) }
										{ m.rate && Number( m.rate ) > 0 ? sprintf( __( ' · %s/h' ), money( m.rate ) ) : '' }
									</Typography>
								</Box>
								<Chip label={ sprintf( _n( '%s day holiday', '%s days holiday', m.holiday ), m.holiday ) } size="small" sx={ { bgcolor: tokens.soft, color: tokens.muted, fontWeight: 600 } } />
								<IconButton size="small" onClick={ ( e ) => { e.stopPropagation(); setConfirmRemove( m ); } } sx={ { color: tokens.muted2 } }>
									<DeleteOutlineIcon fontSize="small" />
								</IconButton>
							</Stack>
						</Card>
					) ) }
				</Stack>
			) ) }

			<Drawer
				anchor="right"
				open={ !! editing }
				onClose={ () => setEditing( null ) }
				disableEnforceFocus
				sx={ { zIndex: 100000 } }
				PaperProps={ { sx: {} } }
			>
				{ editing && (
					<Box sx={ { p: 3 } }>
						<Stack direction="row" alignItems="center" justifyContent="space-between" sx={ { mb: 2 } }>
							<Typography variant="h6" sx={ { fontSize: 18 } }>{ __( 'Team member' ) }</Typography>
							<Stack direction="row" alignItems="center" spacing={ 1.25 }>
								<SavePill status={ saveStatus } safeToClose />
								<Button variant="contained" size="small" onClick={ () => setEditing( null ) }>
									{ __( 'Save & close' ) }
								</Button>
								<IconButton size="small" aria-label={ __( 'Close team member' ) } onClick={ () => setEditing( null ) }><CloseIcon fontSize="small" /></IconButton>
							</Stack>
						</Stack>
						<Stack spacing={ 2 }>
							<TextField label={ __( 'Name' ) } size="small" value={ editing.name } onChange={ ( e ) => patch( editing.id, { name: e.target.value } ) } fullWidth />
							<Stack direction="row" spacing={ 1.5 }>
								<TextField select label={ __( 'Role' ) } size="small" value={ editing.role } onChange={ ( e ) => patch( editing.id, { role: e.target.value } ) } sx={ { flex: 1 } }>
									{ roles.map( ( r ) => <MenuItem key={ r.key } value={ r.key }>{ r.label }</MenuItem> ) }
								</TextField>
								<TextField select label={ __( 'Area' ) } size="small" value={ editing.area } onChange={ ( e ) => patch( editing.id, { area: e.target.value } ) } sx={ { width: 160 } }>
									<MenuItem value="foh">{ __( 'Front of house' ) }</MenuItem>
									<MenuItem value="boh">{ __( 'Back of house' ) }</MenuItem>
									<MenuItem value="both">{ __( 'Both' ) }</MenuItem>
								</TextField>
							</Stack>
							<TextField label={ __( 'Email' ) } type="email" size="small" value={ editing.email } onChange={ ( e ) => patch( editing.id, { email: e.target.value } ) } fullWidth />
							<TextField label={ __( 'Phone' ) } size="small" value={ editing.phone } onChange={ ( e ) => patch( editing.id, { phone: e.target.value } ) } fullWidth />
							<Stack direction="row" spacing={ 1.5 }>
								<TextField label={ sprintf( __( 'Hourly rate (%s)' ), currencySymbol() ) } type="number" size="small" value={ editing.rate } onChange={ ( e ) => patch( editing.id, { rate: e.target.value } ) } sx={ { flex: 1 } } />
								<TextField label={ __( 'Holiday (days/yr)' ) } type="number" size="small" value={ editing.holiday } onChange={ ( e ) => patch( editing.id, { holiday: Math.max( 0, parseInt( e.target.value, 10 ) || 0 ) } ) } sx={ { flex: 1 } } helperText={ ( window.DINEKIT && window.DINEKIT.country && window.DINEKIT.country !== 'GB' ) ? __( 'Paid holiday entitlement per year' ) : __( 'UK min 28 (incl. bank hols)' ) } />
							</Stack>
							<TextField label={ __( 'Contracted hours / week' ) } type="number" size="small" value={ editing.contracted || '' } onChange={ ( e ) => patch( editing.id, { contracted: e.target.value } ) } fullWidth helperText={ __( 'Optional — the rota warns if scheduled hours go over this' ) } />
							<Stack direction="row" alignItems="center" spacing={ 2 }>
								<Box>
									<Typography sx={ { fontSize: 12.5, fontWeight: 600, color: tokens.muted, mb: 0.5 } }>{ __( 'Rota colour' ) }</Typography>
									<Box component="input" type="color" value={ editing.color } onChange={ ( e ) => patch( editing.id, { color: e.target.value } ) } sx={ { width: 46, height: 34, p: 0, border: `1px solid ${ tokens.border2 }`, borderRadius: 1, bgcolor: 'transparent', cursor: 'pointer' } } />
								</Box>
								<Box sx={ { flex: 1 } } />
								<Stack direction="row" alignItems="center" spacing={ 1 }>
									<Switch checked={ editing.active } onChange={ ( e ) => patch( editing.id, { active: e.target.checked } ) } />
									<Typography sx={ { fontSize: 14, fontWeight: 600 } }>{ __( 'Active' ) }</Typography>
								</Stack>
							</Stack>
							{ owner && (
								<Box sx={ { border: `1px solid ${ tokens.border }`, borderRadius: 2, p: 1.75 } }>
									<Typography sx={ { fontSize: 14, fontWeight: 700, mb: 0.5 } }>{ __( 'Login access' ) }</Typography>
									{ editing.login ? (
										<>
											<Typography sx={ { fontSize: 13, color: tokens.muted, mb: 1 } }>
												{ tx( __( 'Can log in as %1$s with %2$s permissions (see Access Control).' ), <strong>{ editing.login.email }</strong>, ( roles.find( ( r ) => r.key === editing.role ) || {} ).label || editing.role ) }
											</Typography>
											<Button size="small" color="error" variant="outlined" disabled={ loginBusy } onClick={ () => setLogin( { action: 'unlink' } ) }>
												{ __( 'Remove login access' ) }
											</Button>
										</>
									) : (
										<>
											<Typography sx={ { fontSize: 13, color: tokens.muted, mb: 1 } }>
												{ __( 'Give this person a login so they can sign in to DineKit with their role’s permissions. They’ll get an email to set a password.' ) }
											</Typography>
											{ linkOffer && linkOffer === editing.email ? (
												<Box data-dk="staff-link-offer" sx={ { bgcolor: tokens.soft, borderRadius: 1.5, p: 1.25, mb: 1 } }>
													<Typography sx={ { fontSize: 13, mb: 1 } }>
														{ tx( __( '%s already has a login on your website. Link it, and they sign in with their usual password.' ), <strong>{ linkOffer }</strong> ) }
													</Typography>
													<Stack direction="row" spacing={ 1 }>
														<Button size="small" variant="contained" data-dk="staff-link" disabled={ loginBusy } onClick={ () => setLogin( { action: 'link', email: linkOffer } ) }>
															{ __( 'Link the existing login' ) }
														</Button>
														<Button size="small" onClick={ () => setLinkOffer( '' ) }>{ __( 'Cancel' ) }</Button>
													</Stack>
												</Box>
											) : (
												<Button
													size="small"
													variant="contained"
													disabled={ loginBusy || ! ( editing.email && /@/.test( editing.email ) ) }
													onClick={ () => setLogin( { action: 'create', email: editing.email } ) }
												>
													{ loginBusy ? __( 'Sending…' ) : __( 'Give login access' ) }
												</Button>
											) }
											{ loginError && (
												<Typography data-dk="staff-login-error" sx={ { fontSize: 12.5, color: tokens.red, mt: 0.75 } }>{ loginError }</Typography>
											) }
											{ ! ( editing.email && /@/.test( editing.email ) ) && (
												<Typography sx={ { fontSize: 12, color: tokens.muted2, mt: 0.75 } }>{ __( 'Add an email above first.' ) }</Typography>
											) }
										</>
									) }
								</Box>
							) }
							<Tooltip title={ __( 'Archives the member — they can be restored, and their shift & leave history is kept' ) }>
								<Button color="error" size="small" startIcon={ <DeleteOutlineIcon /> } onClick={ () => setConfirmRemove( editing ) } sx={ { justifyContent: 'flex-start' } }>
									{ __( 'Remove team member' ) }
								</Button>
							</Tooltip>
						</Stack>
					</Box>
				) }
			</Drawer>
			<ConfirmDialog
				open={ !! confirmRemove }
				title={ confirmRemove ? ( confirmRemove.name ? sprintf( __( 'Remove %s?' ), confirmRemove.name ) : __( 'Remove this member?' ) ) : '' }
				message={ __( 'They\'re archived, not deleted — their shift & leave history is kept and they can be brought back later. They\'ll drop off the rota and team list.' ) }
				confirmLabel={ __( 'Remove' ) }
				onConfirm={ () => { const m = confirmRemove; setConfirmRemove( null ); if ( m ) { remove( m.id ); } } }
				onCancel={ () => setConfirmRemove( null ) }
			/>
		</Page>
	);
}
