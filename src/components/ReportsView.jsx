import React, { useEffect, useMemo, useState } from 'react';
import { Box, Stack, Typography, Button, ToggleButtonGroup, ToggleButton } from '../ui';
import EventSeatIcon from '@mui/icons-material/EventSeat';
import GroupsIcon from '@mui/icons-material/Groups';
import PersonOffIcon from '@mui/icons-material/PersonOff';
import PaymentsIcon from '@mui/icons-material/Payments';
import ReceiptLongIcon from '@mui/icons-material/ReceiptLong';
import ShowChartIcon from '@mui/icons-material/ShowChart';
import FileDownloadOutlinedIcon from '@mui/icons-material/FileDownloadOutlined';
import { tokens } from '../theme';
import { api } from '../api/client';
import { isoDate, addDays, prettyDate } from '../lib/bookings';
import Page from './ui/Page';
import PageHeader from './ui/PageHeader';
import EmptyState from './ui/EmptyState';
import StatTile from './ui/StatTile';
import Card from './ui/Card';
import { TilesSkeleton, ChartSkeleton } from './ui/Skeletons';
import { __, sprintf, _n, tx } from '../lib/i18n';

const RANGES = [
	{ key: '7', label: __( '7 days' ), days: 6 },
	{ key: '30', label: __( '30 days' ), days: 29 },
	{ key: '90', label: __( '90 days' ), days: 89 },
];
const WEEKDAYS = [ __( 'Sun' ), __( 'Mon' ), __( 'Tue' ), __( 'Wed' ), __( 'Thu' ), __( 'Fri' ), __( 'Sat' ) ];

// % change vs the previous period (null → no badge).
function pct( cur, prev ) {
	const c = Number( cur );
	const p = Number( prev );
	if ( ! isFinite( c ) || ! isFinite( p ) || p <= 0 ) {
		return undefined;
	}
	const d = Math.round( ( ( c - p ) / p ) * 100 );
	return d === 0 ? undefined : d;
}

export default function ReportsView( { businessType } ) {
	const [ rangeKey, setRangeKey ] = useState( '30' );
	const [ metric, setMetric ] = useState( 'covers' );
	const [ d, setD ] = useState( null );
	const [ loading, setLoading ] = useState( true );

	const range = useMemo( () => {
		const to = isoDate();
		const from = addDays( to, -RANGES.find( ( r ) => r.key === rangeKey ).days );
		return { from, to };
	}, [ rangeKey ] );

	useEffect( () => {
		let alive = true;
		setLoading( true );
		api.getReports( range ).then( ( res ) => {
			if ( alive ) {
				setD( res );
			}
		} ).finally( () => alive && setLoading( false ) );
		return () => { alive = false; };
	}, [ range ] );

	const isDinein = businessType !== 'takeaway';
	const isTakeaway = businessType !== 'dinein';

	const money = ( n ) => {
		if ( ! d ) {
			return n;
		}
		const v = Number( n || 0 ).toFixed( 2 );
		return d.currencyPos === 'after' ? `${ v }${ d.currency }` : `${ d.currency }${ v }`;
	};

	const exportCsv = () => {
		// Every cell quoted, so a reworded header with a comma can't shift columns.
		const cell = ( v ) => '"' + String( v == null ? '' : v ).replace( /"/g, '""' ) + '"';
		const line = ( cells ) => cells.map( cell ).join( ',' );
		const head = line( [ __( 'date' ), __( 'bookings' ), __( 'covers' ), __( 'orders' ), __( 'food and drink sales' ) ] );
		const rows = d.perDay.map( ( r ) => line( [ r.date, r.bookings, r.covers, r.orders, r.revenue ] ) );
		const dishes = d.topDishes.length
			? [ '', line( [ __( 'top dishes' ) ] ), line( [ __( 'dish' ), __( 'qty' ), __( 'revenue' ) ] ), ...d.topDishes.map( ( t ) => line( [ t.title, t.qty, t.revenue ] ) ) ]
			: [];
		const taxRows = ( d.tax || [] ).length
			? [ '', line( [ ( d.taxRefunds || [] ).length ? __( 'tax on sales' ) : __( 'tax by rate' ) ] ), line( [ __( 'rate' ), __( 'percent' ), __( 'net' ), __( 'tax' ), __( 'gross' ) ] ), ...d.tax.map( ( r ) => line( [ r.name, r.rate, r.net, r.tax, r.gross ] ) ) ]
			: [];
		const taxTable = ( title, list ) => ( list || [] ).length
			? [ '', line( [ title ] ), line( [ __( 'rate' ), __( 'percent' ), __( 'net' ), __( 'tax' ), __( 'gross' ) ] ), ...list.map( ( r ) => line( [ r.name, r.rate, r.net, r.tax, r.gross ] ) ) ]
			: [];
		const refundRows = ( d.taxRefunds || [] ).length ? [ ...taxTable( __( 'tax taken back by refunds' ), d.taxRefunds ), ...taxTable( __( 'tax after refunds' ), d.taxNet ) ] : [];
		const moneyRows = d.money
			? [ '', line( [ __( 'money taken' ) ] ), line( [ __( 'payments taken' ), __( 'refunds' ), __( 'taken after refunds' ), __( 'comps and on account' ), __( 'service charge' ), __( 'tips' ), __( 'discounts' ) ] ),
				line( [ d.money.taken, d.money.refunds, d.money.net, d.money.unreceived, d.charges ? d.charges.service : '', d.charges ? d.charges.tips : '', d.charges ? d.charges.discount : '' ] ) ]
			: [];
		const csv = [ head, ...rows, ...dishes, ...taxRows, ...refundRows, ...moneyRows ].join( '\n' );
		const a = document.createElement( 'a' );
		a.href = URL.createObjectURL( new Blob( [ csv ], { type: 'text/csv' } ) );
		a.download = `dinekit-report-${ d.from }-to-${ d.to }.csv`;
		a.click();
		URL.revokeObjectURL( a.href );
	};

	const prev = d && d.prev;

	return (
		<Page>
			<PageHeader
				title={ __( 'Reports' ) }
				subtitle={ __( "How your restaurant is performing — covers, revenue and what's selling." ) }
				actions={
					<Stack direction="row" spacing={ 1.5 } alignItems="center">
						<ToggleButtonGroup
							size="small"
							exclusive
							value={ rangeKey }
							onChange={ ( e, v ) => v && setRangeKey( v ) }
						>
							{ RANGES.map( ( r ) => (
								<ToggleButton key={ r.key } value={ r.key } sx={ { px: 1.75 } }>
									{ r.label }
								</ToggleButton>
							) ) }
						</ToggleButtonGroup>
						<Button
							variant="outlined"
							size="small"
							startIcon={ <FileDownloadOutlinedIcon sx={ { fontSize: 16 } } /> }
							onClick={ exportCsv }
							disabled={ loading || ! d }
							sx={ { minHeight: 34 } }
						>
							{ __( 'Export' ) }
						</Button>
					</Stack>
				}
			/>

			{ loading || ! d ? (
				<>
					<TilesSkeleton count={ 4 } />
					<ChartSkeleton height={ 240 } />
				</>
			) : (
				<>
					{ /* KPI row — deltas vs the preceding period */ }
					<Stack direction="row" spacing={ 2 } flexWrap="wrap" useFlexGap sx={ { mb: 3 } }>
						{ isDinein && <StatTile label={ __( 'Covers' ) } value={ d.covers } sub={ sprintf( __( '%s/day avg' ), d.coversPerDay ) } icon={ <GroupsIcon /> } tint={ { fg: tokens.accent, bg: tokens.accentSoft } } delta={ prev && pct( d.covers, prev.covers ) } /> }
						{ isDinein && <StatTile label={ __( 'Bookings' ) } value={ d.bookings } sub={ sprintf( __( 'party of %s avg' ), d.avgParty ) } icon={ <EventSeatIcon /> } tint={ { fg: tokens.sky, bg: tokens.skySoft } } delta={ prev && pct( d.bookings, prev.bookings ) } /> }
						{ isDinein && <StatTile label={ __( 'No-show rate' ) } value={ `${ d.noShowRate }%` } sub={ sprintf( _n( '%s no-show', '%s no-shows', d.noShow ), d.noShow ) + ' · ' + sprintf( _n( '%s cancelled', '%s cancelled', d.cancelled ), d.cancelled ) } icon={ <PersonOffIcon /> } tint={ d.noShowRate >= 10 ? { fg: tokens.red, bg: tokens.redSoft } : { fg: tokens.muted, bg: tokens.soft } } /> }
						{ isTakeaway && <StatTile label={ __( 'Food & drink sales' ) } value={ money( d.revenue ) } sub={ sprintf( _n( '%s order', '%s orders', d.orders ), d.orders ) } icon={ <PaymentsIcon /> } tint={ { fg: tokens.green, bg: tokens.greenSoft } } delta={ prev && pct( d.revenue, prev.revenue ) } /> }
						{ isTakeaway && <StatTile label={ __( 'Avg order' ) } value={ money( d.avgOrder ) } icon={ <ReceiptLongIcon /> } tint={ { fg: tokens.violet, bg: tokens.violetSoft } } /> }
					</Stack>

					{ /* Trend chart */ }
					<Card sx={ { mb: 3 } }>
						<Stack direction="row" alignItems="center" justifyContent="space-between" sx={ { mb: 2 } }>
							<Box>
								<Typography sx={ { fontWeight: 650, fontSize: 15 } }>{ __( 'Daily trend' ) }</Typography>
								{ prev && (
									<Typography sx={ { fontSize: 12.5, color: tokens.muted } }>
										{ sprintf( __( 'vs %1$s – %2$s' ), prettyDate( addDays( d.from, -( d.perDay.length ) ) ), prettyDate( addDays( d.from, -1 ) ) ) }
									</Typography>
								) }
							</Box>
							{ isDinein && isTakeaway && (
								<ToggleButtonGroup size="small" exclusive value={ metric } onChange={ ( e, v ) => v && setMetric( v ) }>
									<ToggleButton value="covers" sx={ { px: 1.5 } }>{ __( 'Covers' ) }</ToggleButton>
									<ToggleButton value="revenue" sx={ { px: 1.5 } }>{ __( 'Sales' ) }</ToggleButton>
								</ToggleButtonGroup>
							) }
						</Stack>
						<AreaChart perDay={ d.perDay } metric={ isTakeaway && ! isDinein ? 'revenue' : metric } money={ money } />
					</Card>

					{ /* Money in and out, on the day it happened (payment ledger) */ }
					{ isTakeaway && d.money && (
						<Panel title={ __( 'Money taken' ) } sx={ { mb: 3 } }>
							<Box data-dk="report-money" sx={ { display: 'grid', gridTemplateColumns: { xs: '1fr 1fr', md: 'repeat(4, 1fr)' }, gap: 2, mb: 1.5 } }>
								<Figure label={ __( 'Payments taken' ) } value={ money( d.money.taken ) } />
								<Figure label={ __( 'Refunds' ) } value={ money( d.money.refunds ) } />
								<Figure label={ __( 'Taken after refunds' ) } value={ money( d.money.net ) } strong />
								<Figure label={ __( 'Comps & on account' ) } value={ money( d.money.unreceived ) } />
							</Box>
							{ Object.keys( d.money.methods || {} ).length > 0 && (
								<Typography sx={ { fontSize: 13, color: tokens.ink2, mb: 1 } }>
									{ Object.entries( d.money.methods ).map( ( [ m, v ] ) => `${ methodWord( m ) } ${ money( v ) }` ).join( ' · ' ) }
								</Typography>
							) }
							{ d.charges && (
								<Typography sx={ { fontSize: 13, color: tokens.ink2, mb: 1 } }>
									{ sprintf( __( 'On these orders: service charge %1$s · tips %2$s · discounts %3$s' ), money( d.charges.service ), money( d.charges.tips ), money( d.charges.discount ) ) }
								</Typography>
							) }
							<Muted>{ __( 'Payments count on the day the money was taken, refunds and removed payments on the day they were made. Comps and payments on account are not money received, so they are shown on their own. Food & drink sales above is different: it is the menu price of every order placed in these dates (not cancelled), paid yet or not, before service charge, tips, discounts, refunds and any tax added on top.' ) }</Muted>
						</Panel>
					) }

					{ /* Tax by rate (only once orders carry tax) */ }
					{ ( d.tax || [] ).length > 0 && (
						<Panel title={ __( 'Tax by rate' ) } sx={ { mb: 3 } }>
							<TaxTable title={ ( d.taxRefunds || [] ).length ? __( 'On sales' ) : '' } rows={ d.tax } money={ money } />
							{ ( d.taxRefunds || [] ).length > 0 && (
								<>
									<TaxTable title={ __( 'Taken back by refunds made in these dates' ) } rows={ d.taxRefunds } money={ money } />
									<TaxTable title={ __( 'After refunds' ) } rows={ d.taxNet } money={ money } strong />
								</>
							) }
							<Muted>{ __( 'Sales: orders placed in these dates (not cancelled), with the tax each line was sold at; discounts and service charge are shared across rates. Refunds are taken off on the day the refund was made, using the tax of the lines refunded, so a refund made later never changes an earlier period. Refunds made before version 1.2.31 are already left out of the sales figure.' ) }</Muted>
						</Panel>
					) }

					<Stack direction={ { xs: 'column', lg: 'row' } } spacing={ 3 } alignItems="flex-start">
						{ /* Top dishes */ }
						{ isTakeaway && (
							<Panel title={ __( 'Top dishes' ) } sx={ { flex: 1, width: '100%' } }>
								{ d.topDishes.length === 0 ? (
									<Muted>{ __( 'No orders in this period yet.' ) }</Muted>
								) : (
									<Stack spacing={ 0 }>
										{ d.topDishes.map( ( dish, i ) => (
											// wording-ignore-next-line
											<Stack key={ i } direction="row" alignItems="center" spacing={ 1.5 } sx={ { py: 1, borderBottom: i < d.topDishes.length - 1 ? `1px solid ${ tokens.soft }` : 'none' } }>
												<Typography sx={ { width: 20, color: i < 3 ? tokens.accent : tokens.muted2, fontWeight: i < 3 ? 650 : 400, fontVariantNumeric: 'tabular-nums', fontSize: 13 } }>{ i + 1 }</Typography>
												<Typography sx={ { flex: 1, fontSize: 14, fontWeight: 500 } } noWrap>{ dish.title }</Typography>
												<Typography sx={ { fontSize: 13, color: tokens.muted, fontVariantNumeric: 'tabular-nums' } }>×{ dish.qty }</Typography>
												<Typography sx={ { width: 72, textAlign: 'right', fontWeight: 600, fontVariantNumeric: 'tabular-nums', fontSize: 14 } }>{ money( dish.revenue ) }</Typography>
											</Stack>
										) ) }
									</Stack>
								) }
							</Panel>
						) }

						{ /* Busiest days */ }
						{ isDinein && (
							<Panel title={ __( 'Busiest days' ) } sx={ { flex: 1, width: '100%' } }>
								<WeekdayBars byWeekday={ d.byWeekday } />
								{ d.busiestHour !== null && (
									<Typography sx={ { fontSize: 13, color: tokens.muted, mt: 2 } }>
										{ tx( __( 'Peak arrival time: %s' ), <strong style={ { color: tokens.ink2 } }>{ String( d.busiestHour ).padStart( 2, '0' ) }:00</strong> ) }
									</Typography>
								) }
							</Panel>
						) }

						{ /* Booking sources */ }
						{ isDinein && d.sources.length > 0 && (
							<Panel title={ __( 'Booking sources' ) } sx={ { width: { xs: '100%', lg: 'clamp(240px, 22%, 320px)' }, flexShrink: 0 } }>
								<Stack spacing={ 1 }>
									{ d.sources.map( ( s, i ) => (
										<Stack key={ i } direction="row" alignItems="center" spacing={ 1 }>
											<Box sx={ { width: 8, height: 8, borderRadius: '50%', bgcolor: [ tokens.accent, tokens.violet, tokens.sky, tokens.amber ][ i % 4 ] } } />
											<Typography sx={ { flex: 1, fontSize: 14, textTransform: 'capitalize' } }>{ s.source === 'admin' ? __( 'Added by staff' ) : s.source }</Typography>
											<Typography sx={ { fontSize: 14, fontWeight: 600, fontVariantNumeric: 'tabular-nums' } }>{ s.count }</Typography>
										</Stack>
									) ) }
								</Stack>
							</Panel>
						) }
					</Stack>

					<Typography sx={ { fontSize: 12, color: tokens.muted2, mt: 3 } }>
						{ prettyDate( d.from ) } – { prettyDate( d.to ) }
					</Typography>
				</>
			) }
		</Page>
	);
}

// Gradient area chart — hand-rolled SVG, no library. Hover a point for the
// exact value (native <title> tooltip).
function AreaChart( { perDay, metric, money } ) {
	const vals = perDay.map( ( r ) => Number( metric === 'revenue' ? r.revenue : r.covers ) );
	const total = vals.reduce( ( s, v ) => s + v, 0 );
	if ( total === 0 ) {
		return (
			<EmptyState
				icon={ <ShowChartIcon /> }
				title={ __( 'Nothing to chart yet' ) }
				description={ __( 'Once you take bookings or orders, your daily trend appears here.' ) }
			/>
		);
	}
	const W = 800;
	const H = 190;
	const PAD = 8;
	const max = Math.max( 1, ...vals );
	const step = vals.length > 1 ? ( W - PAD * 2 ) / ( vals.length - 1 ) : 0;
	const y = ( v ) => H - 22 - ( v / max ) * ( H - 40 );
	const pts = vals.map( ( v, i ) => ( { x: PAD + i * step, y: y( v ), v, date: perDay[ i ].date } ) );
	const line = pts.map( ( p ) => `${ p.x.toFixed( 1 ) },${ p.y.toFixed( 1 ) }` ).join( ' ' );
	const area = `${ PAD },${ H - 22 } ${ line } ${ ( W - PAD ).toFixed( 1 ) },${ H - 22 }`;
	const labelStep = Math.ceil( perDay.length / 10 );
	return (
		<Box sx={ { position: 'relative' } }>
			<svg viewBox={ `0 0 ${ W } ${ H }` } width="100%" style={ { display: 'block', height: 'auto' } }>
				<defs>
					<linearGradient id="dkArea" x1="0" y1="0" x2="0" y2="1">
						<stop offset="0%" stopColor={ tokens.accent } stopOpacity="0.20" />
						<stop offset="100%" stopColor={ tokens.accent } stopOpacity="0.01" />
					</linearGradient>
				</defs>
				{ /* Gridlines */ }
				{ [ 0.25, 0.5, 0.75 ].map( ( f ) => (
					<line key={ f } x1={ PAD } x2={ W - PAD } y1={ y( max * f ) } y2={ y( max * f ) } stroke={ tokens.soft } strokeWidth="1" />
				) ) }
				<polygon points={ area } fill="url(#dkArea)" />
				<polyline points={ line } fill="none" stroke={ tokens.accent } strokeWidth="2.2" strokeLinejoin="round" strokeLinecap="round" />
				{ pts.map( ( p, i ) => (
					<g key={ i }>
						<circle cx={ p.x } cy={ p.y } r="9" fill="transparent">
							<title>{ `${ prettyDate( p.date ) }: ${ metric === 'revenue' ? money( p.v ) : sprintf( _n( '%s cover', '%s covers', p.v ), p.v ) }` }</title>
						</circle>
						{ p.v > 0 && p.v === max && (
							<circle cx={ p.x } cy={ p.y } r="3.2" fill={ tokens.accent } stroke="#fff" strokeWidth="1.5" />
						) }
					</g>
				) ) }
				{ /* Last point dot */ }
				<circle cx={ pts[ pts.length - 1 ].x } cy={ pts[ pts.length - 1 ].y } r="3.2" fill={ tokens.accent } stroke="#fff" strokeWidth="1.5" />
				{ /* X labels */ }
				{ pts.map( ( p, i ) => ( i % labelStep === 0 ? (
					<text key={ 'l' + i } x={ p.x } y={ H - 6 } textAnchor="middle" fontSize="10" fill={ tokens.muted2 } fontFamily="inherit">
						{ Number( p.date.slice( 8, 10 ) ) }
					</text>
				) : null ) ) }
			</svg>
		</Box>
	);
}

function WeekdayBars( { byWeekday } ) {
	const max = Math.max( 1, ...byWeekday );
	// Present Mon-first, which reads more naturally for a working week.
	const order = [ 1, 2, 3, 4, 5, 6, 0 ];
	return (
		<Stack spacing={ 1 }>
			{ order.map( ( idx ) => {
				const v = byWeekday[ idx ] || 0;
				const isMax = v === max && v > 0;
				return (
					<Stack key={ idx } direction="row" alignItems="center" spacing={ 1.5 }>
						<Typography sx={ { width: 34, fontSize: 13, color: tokens.muted } }>{ WEEKDAYS[ idx ] }</Typography>
						<Box sx={ { flex: 1, bgcolor: tokens.soft, borderRadius: 999, height: 16, overflow: 'hidden' } }>
							<Box
								sx={ {
									width: `${ ( v / max ) * 100 }%`,
									height: '100%',
									borderRadius: 999,
									background: isMax
										? `linear-gradient(90deg, #6366f1, ${ tokens.accent })` // wording-ignore
										: `${ tokens.accent }55`,
									transition: 'width .3s ease',
								} }
							/>
						</Box>
						<Typography sx={ { width: 32, textAlign: 'right', fontSize: 13, fontWeight: 600, fontVariantNumeric: 'tabular-nums' } }>{ v }</Typography>
					</Stack>
				);
			} ) }
		</Stack>
	);
}

function Panel( { title, children, sx } ) {
	return (
		<Card sx={ sx }>
			<Typography sx={ { fontWeight: 650, fontSize: 15, mb: 2 } }>{ title }</Typography>
			{ children }
		</Card>
	);
}
function Muted( { children } ) {
	return <Typography sx={ { fontSize: 14, color: tokens.muted } }>{ children }</Typography>;
}

function Figure( { label, value, strong } ) {
	return (
		<Box>
			<Typography sx={ { fontSize: 12, color: tokens.muted } }>{ label }</Typography>
			<Typography sx={ { fontSize: strong ? 19 : 17, fontWeight: strong ? 750 : 650, fontVariantNumeric: 'tabular-nums' } }>{ value }</Typography>
		</Box>
	);
}

function methodWord( m ) {
	const words = { cash: __( 'Cash' ), card: __( 'Card' ), voucher: __( 'Voucher' ), comp: __( 'Comp' ), account: __( 'On account' ) };
	return words[ m ] || m;
}

function TaxTable( { title, rows, money, strong } ) {
	return (
		<Box sx={ { mb: 1.5 } }>
			{ title && <Typography sx={ { fontSize: 12.5, fontWeight: 650, color: tokens.ink2, mb: 0.5 } }>{ title }</Typography> }
			<Box component="table" className="dinekit-report-tax" sx={ { width: '100%', borderCollapse: 'collapse', fontSize: 13.5, fontVariantNumeric: 'tabular-nums', '& td, & th': { py: 0.75, pl: 2, borderBottom: `1px solid ${ tokens.soft }` }, '& th': { textAlign: 'right', fontWeight: 600, color: tokens.muted, fontSize: 12 }, '& td': { textAlign: 'right' }, '& td:first-of-type, & th:first-of-type': { textAlign: 'left' } } }>
				<thead>
					<tr><th>{ __( 'Rate' ) }</th><th>{ __( 'Net' ) }</th><th>{ __( 'Tax' ) }</th><th>{ __( 'Gross' ) }</th></tr>
				</thead>
				<tbody>
					{ rows.map( ( r, i ) => (
						<tr key={ i } style={ strong ? { fontWeight: 650 } : undefined }>
							<td>{ r.name } { Number( r.rate ) }%</td>
							<td>{ money( r.net ) }</td>
							<td style={ { fontWeight: 600 } }>{ money( r.tax ) }</td>
							<td>{ money( r.gross ) }</td>
						</tr>
					) ) }
				</tbody>
			</Box>
		</Box>
	);
}
