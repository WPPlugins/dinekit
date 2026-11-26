import React, { useEffect, useRef, useState } from 'react';
import { Box, Stack, Typography, TextField, MenuItem, Button, IconButton, Switch } from '../ui';
import AddIcon from '@mui/icons-material/Add';
import DeleteOutlineIcon from '@mui/icons-material/DeleteOutline';
import { tokens } from '../theme';
import { api } from '../api/client';
import { useToast } from './Toast';
import Card from './ui/Card';
import { setTaxRates, rateLabel } from '../lib/taxRates';
import { __, sprintf } from '../lib/i18n';

const small = { fontSize: 12, color: tokens.muted, mb: 0.5 };
const help = { fontSize: 12, color: tokens.muted2, mt: 0.5 };

// A new rate's id, made here so typing never waits on the server.
const newId = () => 'tr_' + Math.random().toString( 36 ).slice( 2, 10 ).replace( /[^a-z0-9]/g, 'x' ).padEnd( 8, '0' );

const BUSINESS = [
	[ 'legal_name', __( 'Legal business name' ), __( 'The registered name, if it differs from your restaurant name.' ) ],
	[ 'company_no', __( 'Company registration number' ), '' ],
	[ 'tax_no', __( 'VAT / tax number' ), '' ],
	[ 'phone', __( 'Phone' ), '' ],
	[ 'email', __( 'Email' ), '' ],
];

// Tax rates, where they apply, and the business details printed on receipts.
// Nothing here changes a restaurant that leaves it empty.
export default function TaxSettings() {
	const [ data, setData ] = useState( null );
	const debounce = useRef( null );
	const latest = useRef( null );
	const toast = useToast();

	useEffect( () => {
		api.getTax()
			.then( ( d ) => setData( d ) )
			.catch( () => setData( false ) );
	}, [] );

	if ( data === null || data === false ) {
		return null; // Loading, or this user can't change settings.
	}
	const s = data.settings;
	const rates = s.rates || [];

	const persist = ( next ) => {
		latest.current = next;
		clearTimeout( debounce.current );
		debounce.current = setTimeout( () => {
			const d = latest.current;
			const menus = {};
			d.menus.forEach( ( m ) => ( menus[ m.id ] = m.rate || '' ) );
			const sections = {};
			d.sections.forEach( ( x ) => ( sections[ x.id ] = x.rate || '' ) );
			const filled = ( d.settings.rates || [] ).filter( ( r ) => String( r.name ).trim() !== '' || String( r.rate ).trim() !== '' );
			api.saveTax( { ...d.settings, rates: filled, menus, sections } )
				.then( ( saved ) => {
					setTaxRates( saved.settings.rates || [] );
					// Pick up the default the server chose for a first rate.
					setData( ( cur ) => ( cur ? { ...cur, settings: { ...cur.settings, default_rate: saved.settings.default_rate, charge_rate: saved.settings.charge_rate } } : cur ) );
				} )
				.catch( ( e ) => toast.error( __( 'Couldn’t save tax settings' ), e.message ) );
		}, 600 );
	};
	const update = ( patch ) => {
		const next = { ...data, ...patch };
		setData( next );
		persist( next );
	};
	const setSetting = ( patch ) => update( { settings: { ...s, ...patch } } );
	const setRate = ( i, patch ) => setSetting( { rates: rates.map( ( r, idx ) => ( idx === i ? { ...r, ...patch } : r ) ) } );
	const addRate = () => setSetting( { rates: [ ...rates, { id: newId(), name: '', rate: '' } ] } );
	const removeRate = ( i ) => {
		const gone = rates[ i ].id;
		update( {
			settings: {
				...s,
				rates: rates.filter( ( _, idx ) => idx !== i ),
				default_rate: s.default_rate === gone ? '' : s.default_rate,
				charge_rate: s.charge_rate === gone ? '' : s.charge_rate,
			},
			menus: data.menus.map( ( m ) => ( m.rate === gone ? { ...m, rate: '' } : m ) ),
			sections: data.sections.map( ( x ) => ( x.rate === gone ? { ...x, rate: '' } : x ) ),
		} );
	};
	const setTermRate = ( key, id, rate ) => update( { [ key ]: data[ key ].map( ( t ) => ( t.id === id ? { ...t, rate } : t ) ) } );
	const named = rates.filter( ( r ) => r.name !== '' || r.rate !== '' );

	return (
		<Card>
			<Typography sx={ { fontWeight: 650, fontSize: 15 } }>{ __( 'Tax and receipts' ) }</Typography>
			<Typography sx={ { fontSize: 13, color: tokens.muted, mt: 0.25, mb: 2 } }>
				{ __( 'Add the tax rates you charge and DineKit works out the tax on every order, keeps it with the order, and shows it on receipts. Leave this empty if you don’t need tax on receipts.' ) }
			</Typography>

			<Stack spacing={ 2.5 }>
				<Box data-dk="tax-prices">
					<Typography sx={ small }>{ __( 'Your menu prices' ) }</Typography>
					<TextField select size="small" value={ s.prices === 'exclusive' ? 'exclusive' : 'inclusive' } onChange={ ( e ) => setSetting( { prices: e.target.value } ) } sx={ { minWidth: 320 } } data-dk="tax-prices-select">
						<MenuItem value="inclusive">{ __( 'Include tax (the price on the menu is what guests pay)' ) }</MenuItem>
						<MenuItem value="exclusive">{ __( 'Are before tax (tax is added at checkout)' ) }</MenuItem>
					</TextField>
					<Typography sx={ help }>
						{ s.prices === 'exclusive'
							? __( 'Guests see the tax added on the order page, the bill and the receipt, and card payments include it. Orders already open keep the way they were made.' )
							: __( 'Most of Europe and the UK work this way. Choose “before tax” if, like in the US and Canada, tax is added on top.' ) }
					</Typography>
				</Box>

				<Box>
					<Typography sx={ small }>{ __( 'Tax rates' ) }</Typography>
					<Stack spacing={ 1 }>
						{ rates.map( ( r, i ) => (
							<Stack key={ r.id } direction="row" spacing={ 1 } alignItems="center" data-dk="tax-rate-row">
								<TextField
									size="small"
									placeholder={ __( 'Name (e.g. Standard VAT)' ) }
									value={ r.name }
									onChange={ ( e ) => setRate( i, { name: e.target.value } ) }
									sx={ { flex: 1, maxWidth: 280 } }
									inputProps={ { 'aria-label': __( 'Rate name' ) } }
								/>
								<TextField
									size="small"
									placeholder="20"
									value={ r.rate }
									onChange={ ( e ) => setRate( i, { rate: e.target.value } ) }
									sx={ { width: 90 } }
									inputProps={ { 'aria-label': __( 'Rate percent' ), inputMode: 'decimal' } }
								/>
								<Typography sx={ { color: tokens.muted } }>%</Typography>
								<IconButton size="small" aria-label={ __( 'Remove rate' ) } onClick={ () => removeRate( i ) } sx={ { color: tokens.muted2 } }>
									<DeleteOutlineIcon fontSize="small" />
								</IconButton>
							</Stack>
						) ) }
					</Stack>
					<Button size="small" startIcon={ <AddIcon /> } onClick={ addRate } sx={ { mt: 1, color: tokens.accent } } data-dk="add-tax-rate">
						{ __( 'Add a rate' ) }
					</Button>
				</Box>

				{ named.length > 0 && (
					<Stack direction={ { xs: 'column', sm: 'row' } } spacing={ 2 }>
						<Box>
							<Typography sx={ small }>{ __( 'Default rate' ) }</Typography>
							<TextField select size="small" value={ s.default_rate || '' } onChange={ ( e ) => setSetting( { default_rate: e.target.value } ) } sx={ { minWidth: 220 } } data-dk="default-rate">
								{ named.map( ( r ) => (
									<MenuItem key={ r.id } value={ r.id }>{ rateLabel( r ) }</MenuItem>
								) ) }
							</TextField>
							<Typography sx={ help }>{ __( 'Used for every dish unless its menu, section or the dish itself says otherwise.' ) }</Typography>
						</Box>
						<Box>
							<Typography sx={ small }>{ __( 'Service charge and delivery fee' ) }</Typography>
							<TextField select size="small" value={ s.charge_rate || '' } onChange={ ( e ) => setSetting( { charge_rate: e.target.value } ) } sx={ { minWidth: 220 } }>
								<MenuItem value="">{ __( 'Same as the default rate' ) }</MenuItem>
								{ named.map( ( r ) => (
									<MenuItem key={ r.id } value={ r.id }>{ rateLabel( r ) }</MenuItem>
								) ) }
							</TextField>
							<Typography sx={ help }>{ __( 'Tips never carry tax.' ) }</Typography>
						</Box>
					</Stack>
				) }

				{ named.length > 1 && data.menus.length > 0 && (
					<Box data-dk="tax-where">
						<Typography sx={ small }>{ __( 'Where each rate applies' ) }</Typography>
						<Typography sx={ { ...help, mt: 0, mb: 1 } }>
							{ __( 'Set a rate on a whole menu or a section. A single dish, or a paid option, can also have its own rate in its editor.' ) }
						</Typography>
						<Stack spacing={ 1.25 }>
							{ data.menus.map( ( m ) => (
								<Box key={ m.id } sx={ { border: `1px solid ${ tokens.border }`, borderRadius: 2, p: 1.25 } }>
									<TermRow
										label={ m.name }
										bold
										value={ m.rate }
										rates={ named }
										empty={ __( 'Default rate' ) }
										onChange={ ( v ) => setTermRate( 'menus', m.id, v ) }
									/>
									{ data.sections.filter( ( x ) => x.menu === m.id ).map( ( x ) => (
										<TermRow
											key={ x.id }
											label={ x.name }
											value={ x.rate }
											rates={ named }
											empty={ __( 'Same as the menu' ) }
											onChange={ ( v ) => setTermRate( 'sections', x.id, v ) }
										/>
									) ) }
								</Box>
							) ) }
							{ data.sections.some( ( x ) => ! x.menu ) && (
								<Box sx={ { border: `1px solid ${ tokens.border }`, borderRadius: 2, p: 1.25 } }>
									<Typography sx={ { fontSize: 13.5, fontWeight: 600, color: tokens.ink, py: 0.5 } }>{ __( 'Shared sections' ) }</Typography>
									{ data.sections.filter( ( x ) => ! x.menu ).map( ( x ) => (
										<TermRow
											key={ x.id }
											label={ x.name }
											value={ x.rate }
											rates={ named }
											empty={ __( 'Same as the menu' ) }
											onChange={ ( v ) => setTermRate( 'sections', x.id, v ) }
										/>
									) ) }
								</Box>
							) }
						</Stack>
					</Box>
				) }

				<Box>
					<Typography sx={ { fontWeight: 600, fontSize: 13.5, mb: 0.25 } }>{ __( 'Business details on receipts' ) }</Typography>
					<Typography sx={ { ...help, mt: 0, mb: 1.5 } }>
						{ __( 'Printed at the top of printed and emailed receipts. Your restaurant address comes from Restaurant details above. Fill in only what you need.' ) }
					</Typography>
					<Box sx={ { display: 'grid', gridTemplateColumns: { xs: '1fr', sm: '1fr 1fr' }, gap: 2 } }>
						{ BUSINESS.map( ( [ key, label, hint ] ) => (
							<Box key={ key }>
								<Typography sx={ small }>{ label }</Typography>
								<TextField size="small" fullWidth value={ s[ key ] || '' } onChange={ ( e ) => setSetting( { [ key ]: e.target.value } ) } inputProps={ { 'data-dk': 'biz-' + key } } />
								{ hint && <Typography sx={ help }>{ hint }</Typography> }
							</Box>
						) ) }
						<Box sx={ { gridColumn: { sm: '1 / -1' } } }>
							<Typography sx={ small }>{ __( 'Registered address' ) }</Typography>
							<TextField size="small" fullWidth multiline minRows={ 2 } value={ s.reg_address || '' } onChange={ ( e ) => setSetting( { reg_address: e.target.value } ) } />
							<Typography sx={ help }>{ __( 'Only if your registered office is not the restaurant.' ) }</Typography>
						</Box>
					</Box>
				</Box>

				<Box data-dk="receipt-numbers">
					<Stack direction="row" alignItems="center" spacing={ 1 }>
						<Switch checked={ !! s.receipt_numbers } onChange={ ( e ) => setSetting( { receipt_numbers: e.target.checked } ) } aria-label={ __( 'Number my receipts' ) } data-dk="receipt-numbers-switch" />
						<Typography sx={ { fontWeight: 600, fontSize: 13.5 } }>{ __( 'Number my receipts' ) }</Typography>
					</Stack>
					<Typography sx={ { ...help, mt: 0 } }>
						{ __( 'Each order gets the next receipt number when it is fully paid. Numbers never repeat or skip back. Every print and email of a receipt is logged on the order, and a reprint says COPY.' ) }
					</Typography>
					{ s.receipt_numbers && (
						<Box sx={ { mt: 1 } }>
							<Typography sx={ small }>{ __( 'Number starts with (optional)' ) }</Typography>
							<TextField size="small" placeholder="R-" value={ s.receipt_prefix || '' } onChange={ ( e ) => setSetting( { receipt_prefix: e.target.value } ) } sx={ { width: 140 } } inputProps={ { maxLength: 12, 'data-dk': 'receipt-prefix' } } />
							<Typography sx={ help }>{ sprintf( __( 'Example: %s' ), ( s.receipt_prefix || '' ) + '000123' ) }</Typography>
						</Box>
					) }
				</Box>
			</Stack>
		</Card>
	);
}

function TermRow( { label, bold, value, rates, empty, onChange } ) {
	return (
		<Stack direction="row" alignItems="center" spacing={ 1 } sx={ { py: 0.5, pl: bold ? 0 : 2 } }>
			<Typography sx={ { flex: 1, fontSize: 13.5, fontWeight: bold ? 600 : 400, color: tokens.ink, minWidth: 0 } }>{ label }</Typography>
			<TextField select size="small" value={ value || '' } onChange={ ( e ) => onChange( e.target.value ) } sx={ { minWidth: 200 } } inputProps={ { 'aria-label': label } }>
				<MenuItem value="">{ empty }</MenuItem>
				{ rates.map( ( r ) => (
					<MenuItem key={ r.id } value={ r.id }>{ rateLabel( r ) }</MenuItem>
				) ) }
			</TextField>
		</Stack>
	);
}
