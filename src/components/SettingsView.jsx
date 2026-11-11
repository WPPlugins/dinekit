import React, { useEffect, useRef, useState } from 'react';
import {
	Box,
	Stack,
	Typography,
	TextField,
	ToggleButtonGroup,
	ToggleButton,
	MenuItem,
	CircularProgress,
} from '../ui';
import { tokens } from '../theme';
import { api } from '../api/client';
import { useToast } from './Toast';
import Page from './ui/Page';
import PageHeader from './ui/PageHeader';
import Card from './ui/Card';
import { COUNTRIES, postcodeLabel, regionLabel } from '../lib/l10n';
import TaxSettings from './TaxSettings';
import { __, sprintf } from '../lib/i18n';

// Venue categories — keys mirror includes/settings.php venue_types(), which
// maps them to schema.org FoodEstablishment subtypes for local search.
const VENUE_TYPES = [
	[ 'restaurant', __( 'Restaurant' ) ],
	[ 'cafe', __( 'Café / coffee shop' ) ],
	[ 'pub', __( 'Pub / bar' ) ],
	[ 'fast_food', __( 'Fast food / takeaway' ) ],
	[ 'bakery', __( 'Bakery' ) ],
	[ 'ice_cream', __( 'Ice cream shop' ) ],
	[ 'brewery', __( 'Brewery' ) ],
	[ 'winery', __( 'Winery' ) ],
	[ 'other', __( 'Other food business' ) ],
];

const PRESETS = [ '#b91c1c', '#0ea5e9', '#16a34a', '#7c3aed', '#d97706', '#0f172a', '#db2777' ];

// Brand + currency settings — applied globally to every menu on the frontend.
export default function SettingsView() {
	const [ settings, setSettings ] = useState( null );
	const [ loading, setLoading ] = useState( true );
	const [ saveState, setSaveState ] = useState( '' );
	const debounce = useRef( null );
	const toast = useToast();

	useEffect( () => {
		api.getSettings().then( ( s ) => {
			setSettings( s );
			setLoading( false );
		} );
	}, [] );

	const update = ( patch ) => {
		const next = { ...settings, ...patch };
		setSettings( next );
		clearTimeout( debounce.current );
		setSaveState( 'saving' );
		debounce.current = setTimeout( () => {
			api.saveSettings( next )
				.then( () => setSaveState( 'saved' ) )
				.catch( ( e ) => {
					setSaveState( '' );
					toast.error( __( 'Couldn’t save settings' ), e.message );
				} );
		}, 400 );
	};

	if ( loading ) {
		return (
			<Box sx={ { display: 'flex', justifyContent: 'center', mt: 8 } }>
				<CircularProgress />
			</Box>
		);
	}

	return (
		<Page>
			{ /* Save feedback lives in the topbar pill only — a second "Saving…"
			     here read as a bug to users (it showed twice). */ }
			<PageHeader
				title={ __( 'Settings' ) }
				subtitle={ __( 'These apply to every DineKit menu on your website.' ) }
			/>

			<Stack spacing={ 2.5 }>
				<Card>
					<Typography sx={ { fontWeight: 650, fontSize: 15 } }>{ __( 'Brand' ) }</Typography>
					<Typography sx={ { fontSize: 13, color: tokens.muted, mt: 0.25, mb: 2 } }>
						{ __( 'Used for section headings, badges and accents on your menu.' ) }
					</Typography>
					<Stack direction="row" spacing={ 1 } alignItems="center" flexWrap="wrap" useFlexGap sx={ { rowGap: 1 } }>
						{ PRESETS.map( ( c ) => (
							<Box
								key={ c }
								onClick={ () => update( { accent: c } ) }
								sx={ {
									width: 28,
									height: 28,
									borderRadius: '50%',
									bgcolor: c,
									cursor: 'pointer',
									boxShadow: 'inset 0 0 0 2px #fff',
									outline: settings.accent === c ? `2px solid ${ tokens.accent }` : '2px solid transparent', // wording-ignore
									outlineOffset: '1px',
									transition: 'outline-color 0.15s',
								} }
							/>
						) ) }
						<Box
							component="input"
							type="color"
							value={ settings.accent }
							onChange={ ( e ) => update( { accent: e.target.value } ) }
							sx={ { width: 36, height: 28, border: `1px solid ${ tokens.border }`, borderRadius: 1, p: 0, cursor: 'pointer', bgcolor: 'transparent' } }
						/>
						<Typography sx={ { fontFamily: 'monospace', fontSize: 13, color: tokens.muted } }>
							{ settings.accent }
						</Typography>
					</Stack>
				</Card>

				<Card>
					<Typography sx={ { fontWeight: 650, fontSize: 15, mb: 2 } }>{ __( 'Currency' ) }</Typography>
					<Stack direction="row" spacing={ 2 } alignItems="flex-end" flexWrap="wrap">
						<Box>
							<Typography sx={ { fontSize: 12, color: tokens.muted, mb: 0.5 } }>{ __( 'Symbol' ) }</Typography>
							<TextField
								value={ settings.currency }
								onChange={ ( e ) => update( { currency: e.target.value } ) }
								sx={ { width: 90 } }
								inputProps={ { maxLength: 8 } }
							/>
						</Box>
						<Box>
							<Typography sx={ { fontSize: 12, color: tokens.muted, mb: 0.5 } }>{ __( 'Position' ) }</Typography>
							<ToggleButtonGroup
								exclusive
								size="small"
								value={ settings.currencyPosition }
								onChange={ ( e, v ) => v && update( { currencyPosition: v } ) }
							>
								<ToggleButton value="before" sx={ { textTransform: 'none' } }>
									{ settings.currency }9.50
								</ToggleButton>
								<ToggleButton value="after" sx={ { textTransform: 'none' } }>
									9.50{ settings.currency }
								</ToggleButton>
							</ToggleButtonGroup>
						</Box>
					</Stack>
					<Typography sx={ { fontSize: 12.5, color: tokens.muted, mt: 1.5 } }>
						{ sprintf(
							__( 'Prices will show as %s' ),
							settings.currencyPosition === 'after'
								? `9.50${ settings.currency }`
								: `${ settings.currency }9.50`
						) }
					</Typography>
				</Card>

				<Card>
					<Typography sx={ { fontWeight: 650, fontSize: 15 } }>{ __( 'Restaurant details' ) }</Typography>
					<Typography sx={ { fontSize: 13, color: tokens.muted, mt: 0.25, mb: 2 } }>
						{ __( 'Your country and address help local search (like Google) show your restaurant correctly, and set the right labels across DineKit.' ) }
					</Typography>
					<Stack spacing={ 2 }>
						<Box>
							<Typography sx={ { fontSize: 12, color: tokens.muted, mb: 0.5 } }>{ __( 'Venue type' ) }</Typography>
							<TextField
								select
								value={ settings.venue_type || 'restaurant' }
								onChange={ ( e ) => update( { venue_type: e.target.value } ) }
								sx={ { minWidth: 240 } }
							>
								{ VENUE_TYPES.map( ( [ value, label ] ) => (
									<MenuItem key={ value } value={ value }>{ label }</MenuItem>
								) ) }
							</TextField>
							<Typography sx={ { fontSize: 12, color: tokens.muted, mt: 0.5 } }>
								{ __( 'Tells search engines exactly what kind of place you are.' ) }
							</Typography>
						</Box>
						<Box>
							<Typography sx={ { fontSize: 12, color: tokens.muted, mb: 0.5 } }>{ __( 'Country' ) }</Typography>
							<TextField
								select
								value={ settings.country || '' }
								onChange={ ( e ) => update( { country: e.target.value } ) }
								sx={ { minWidth: 240 } }
							>
								<MenuItem value="">{ __( 'Select a country…' ) }</MenuItem>
								{ COUNTRIES.map( ( [ code, name ] ) => (
									<MenuItem key={ code } value={ code }>{ name }</MenuItem>
								) ) }
							</TextField>
						</Box>
						<Box>
							<Typography sx={ { fontSize: 12, color: tokens.muted, mb: 0.5 } }>{ __( 'Street address' ) }</Typography>
							<TextField
								value={ settings.addr_street || '' }
								onChange={ ( e ) => update( { addr_street: e.target.value } ) }
								fullWidth
							/>
						</Box>
						<Stack direction={ { xs: 'column', sm: 'row' } } spacing={ 2 }>
							<Box sx={ { flex: 1 } }>
								<Typography sx={ { fontSize: 12, color: tokens.muted, mb: 0.5 } }>{ __( 'Town / City' ) }</Typography>
								<TextField
									value={ settings.addr_city || '' }
									onChange={ ( e ) => update( { addr_city: e.target.value } ) }
									fullWidth
								/>
							</Box>
							<Box sx={ { flex: 1 } }>
								<Typography sx={ { fontSize: 12, color: tokens.muted, mb: 0.5 } }>
									{ postcodeLabel( settings.country ) }
								</Typography>
								<TextField
									value={ settings.addr_postcode || '' }
									onChange={ ( e ) => update( { addr_postcode: e.target.value } ) }
									fullWidth
								/>
							</Box>
							<Box sx={ { flex: 1 } }>
								<Typography sx={ { fontSize: 12, color: tokens.muted, mb: 0.5 } }>
									{ regionLabel( settings.country ) }{ ' ' }
									<Box component="span" sx={ { color: tokens.muted2 } }>{ __( '(optional)' ) }</Box>
								</Typography>
								<TextField
									value={ settings.addr_region || '' }
									onChange={ ( e ) => update( { addr_region: e.target.value } ) }
									fullWidth
								/>
							</Box>
						</Stack>
					</Stack>
				</Card>

				<TaxSettings />
			</Stack>
		</Page>
	);
}
