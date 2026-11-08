import React, { useEffect, useState } from 'react';
import { Box, Stack, Typography, TextField, CircularProgress } from '../ui';
import WarningAmberIcon from '@mui/icons-material/WarningAmber';
import { tokens } from '../theme';
import { api } from '../api/client';
import { money } from '../lib/l10n';
import Card from './ui/Card';
import { __, _n, sprintf, tx } from '../lib/i18n';

const pad = ( n ) => ( n < 10 ? '0' : '' ) + n;
const todayIso = () => {
	const d = new Date();
	return d.getFullYear() + '-' + pad( d.getMonth() + 1 ) + '-' + pad( d.getDate() );
};

function Tile( { label, value, sub, tint } ) {
	return (
		<Card sx={ { p: 2 } }>
			<Typography sx={ { fontSize: 11, fontWeight: 700, textTransform: 'uppercase', letterSpacing: '0.04em', color: tokens.muted, mb: 0.5 } }>{ label }</Typography>
			<Typography sx={ { fontSize: 26, fontWeight: 750, color: tint || tokens.ink, lineHeight: 1.1 } }>{ value }</Typography>
			{ sub && <Typography sx={ { fontSize: 12, color: tokens.muted, mt: 0.25 } }>{ sub }</Typography> }
		</Card>
	);
}

// "Are we staffed?" — covers vs capacity and staff-on vs the staff those covers
// imply, computed from DineKit's own bookings, floor, turn time and rota.
export default function StaffDashboard() {
	const [ date, setDate ] = useState( todayIso );
	const [ ops, setOps ] = useState( null );
	const [ cfg, setCfg ] = useState( null );

	useEffect( () => {
		api.getStaffSettings().then( setCfg );
	}, [] );
	useEffect( () => {
		setOps( null );
		api.getStaffOps( date ).then( setOps );
	}, [ date ] );

	const saveCfg = ( p ) => {
		const next = { ...cfg, ...p };
		setCfg( next );
		api.saveStaffSettings( next ).then( () => api.getStaffOps( date ).then( setOps ) );
	};

	const under = ops && ops.overUnderPct < -5;
	const over = ops && ops.overUnderPct > 15;
	const statusTint = under ? tokens.red : over ? tokens.amber : tokens.green;
	const summary = ops
		? ( ops.required === 0
			? sprintf( __( 'No covers booked for this day yet — %s staff scheduled.' ), ops.staffOn )
			: under
				? sprintf( __( 'Understaffed by ~%1$s%% — %2$s front-of-house on, ~%3$s needed for %4$s covers.' ), Math.abs( ops.overUnderPct ), ops.serversOn, ops.required, ops.covers )
				: over
					? sprintf( __( 'Overstaffed by ~%1$s%% — %2$s on vs ~%3$s needed. Room to trim labour.' ), ops.overUnderPct, ops.serversOn, ops.required )
					: sprintf( __( 'Well matched — %1$s front-of-house on for %2$s covers (~%3$s needed).' ), ops.serversOn, ops.covers, ops.required ) )
		: '';

	return (
		<Box>
			<Stack direction="row" alignItems="center" spacing={ 1.5 } sx={ { mb: 2 } }>
				<TextField type="date" size="small" value={ date } onChange={ ( e ) => setDate( e.target.value || todayIso() ) } sx={ { width: 170 } } />
				<Box sx={ { flex: 1 } } />
				{ ! ops && <CircularProgress size={ 18 } /> }
			</Stack>

			{ ops && (
				<>
					<Box sx={ { mb: 2, p: 2, borderRadius: '12px', bgcolor: `${ statusTint }14`, border: `1px solid ${ statusTint }33` } }>
						<Typography sx={ { fontWeight: 700, fontSize: 15, color: statusTint } }>{ summary }</Typography>
					</Box>

					{ ops.clashCount > 0 && (
						<Box sx={ { mb: 2, p: 2, borderRadius: '12px', bgcolor: `${ tokens.amber }14`, border: `1px solid ${ tokens.amber }55` } }>
							<Typography sx={ { fontWeight: 750, fontSize: 14, color: tokens.amber, mb: 0.75, display: 'flex', alignItems: 'center', gap: 0.75 } }>
								<WarningAmberIcon sx={ { fontSize: 18 } } />
								{ sprintf( _n( '%s potential holiday clash — needs attention', '%s potential holiday clashes — needs attention', ops.clashCount ), ops.clashCount ) }
							</Typography>
							<Stack spacing={ 0.5 }>
								{ ops.clashes.map( ( c, i ) => (
									<Typography key={ i } sx={ { fontSize: 13, color: tokens.ink2, lineHeight: 1.45 } }>
										{ c.from !== c.to
											? tx( __( '%1$s (%2$s) is on the rota %3$s–%4$s but on approved holiday (%5$s → %6$s). Left as-is you’ll pay both the holiday and the shift — remove the shift, or move the holiday.' ), <strong>{ c.name }</strong>, c.role, c.start, c.end, c.from, c.to )
											: tx( __( '%1$s (%2$s) is on the rota %3$s–%4$s but on approved holiday. Left as-is you’ll pay both the holiday and the shift — remove the shift, or move the holiday.' ), <strong>{ c.name }</strong>, c.role, c.start, c.end ) }
									</Typography>
								) ) }
							</Stack>
						</Box>
					) }

					<Box sx={ { display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(200px, 1fr))', gap: 1.5, mb: 2 } }>
						<Tile label={ __( 'Covers booked' ) } value={ ops.covers } sub={ sprintf( __( 'of ~%s seats-capacity' ), ops.theoretical ) } />
						<Tile label={ __( 'Capacity used' ) } value={ `${ ops.capacityPct }%` } sub={ sprintf( __( '%1$s seats · %2$sh · %3$sm turns' ), ops.seats, ops.serviceHours, ops.turnTime ) } tint={ ops.capacityPct > 90 ? tokens.amber : tokens.ink } />
						<Tile label={ __( 'Front-of-house on' ) } value={ `${ ops.serversOn }/${ ops.required || 0 }` } sub={ __( 'scheduled / needed' ) } tint={ statusTint } />
						<Tile label={ __( 'Labour today' ) } value={ money( ops.labourCost ) } sub={ sprintf( __( '%s staff scheduled' ), ops.staffOn ) } />
					</Box>
				</>
			) }

			{ cfg && (
				<Card sx={ { p: 2.5 } }>
					<Typography sx={ { fontWeight: 650, fontSize: 15, color: tokens.ink, mb: 0.25 } }>{ __( 'Labour rules' ) }</Typography>
					<Typography sx={ { fontSize: 12.5, color: tokens.muted, mb: 1.5 } }>{ __( 'Tune these to your venue — they drive the numbers above.' ) }</Typography>
					<Stack direction="row" spacing={ 1.5 } flexWrap="wrap" useFlexGap>
						<TextField
							label={ __( 'Covers per server' ) }
							type="number"
							size="small"
							value={ cfg.covers_per_server }
							onChange={ ( e ) => saveCfg( { covers_per_server: Math.max( 1, parseInt( e.target.value, 10 ) || 1 ) } ) }
							helperText={ __( 'Fine dining ~14 · casual ~20 · fast ~35' ) }
							sx={ { width: 170 } }
						/>
						<TextField
							label={ __( 'Seat utilisation %' ) }
							type="number"
							size="small"
							value={ cfg.utilisation }
							onChange={ ( e ) => saveCfg( { utilisation: Math.max( 10, Math.min( 100, parseInt( e.target.value, 10 ) || 10 ) ) } ) }
							helperText={ __( 'Realistic fill per turn (~65–85%)' ) }
							sx={ { width: 170 } }
						/>
						<TextField
							label={ __( 'Target labour %' ) }
							type="number"
							size="small"
							value={ cfg.target_labour_pct }
							onChange={ ( e ) => saveCfg( { target_labour_pct: Math.max( 1, Math.min( 90, parseInt( e.target.value, 10 ) || 1 ) ) } ) }
							helperText={ __( 'Of sales (casual ~25–30%)' ) }
							sx={ { width: 170 } }
						/>
						<TextField
							label={ __( 'Break after (hours)' ) }
							type="number"
							size="small"
							value={ cfg.break_over_hours }
							onChange={ ( e ) => saveCfg( { break_over_hours: Math.max( 0, Math.min( 24, parseInt( e.target.value, 10 ) || 0 ) ) } ) }
							helperText={ __( 'Shifts longer than this get a break' ) }
							sx={ { width: 170 } }
						/>
						<TextField
							label={ __( 'Break length (mins)' ) }
							type="number"
							size="small"
							value={ cfg.break_mins }
							onChange={ ( e ) => saveCfg( { break_mins: Math.max( 0, Math.min( 120, parseInt( e.target.value, 10 ) || 0 ) ) } ) }
							helperText={ __( 'Unpaid, deducted from rota hours · 0 = off' ) }
							sx={ { width: 170 } }
						/>
					</Stack>
				</Card>
			) }
		</Box>
	);
}
