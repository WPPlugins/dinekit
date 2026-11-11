import React, { useState } from 'react';
import {
	Box,
	Stack,
	Typography,
	TextField,
	IconButton,
	Button,
	Chip,
	Menu,
	MenuItem,
	Tooltip,
	ToggleButton,
	ToggleButtonGroup,
} from '../ui';
import AddIcon from '@mui/icons-material/Add';
import DeleteOutlineIcon from '@mui/icons-material/DeleteOutline';
import TuneIcon from '@mui/icons-material/Tune';
import LinkIcon from '@mui/icons-material/Link';
import BookmarkAddOutlinedIcon from '@mui/icons-material/BookmarkAddOutlined';
import ContentCopyIcon from '@mui/icons-material/ContentCopy';
import EditIcon from '@mui/icons-material/Edit';
import { tokens } from '../theme';
import { isMoneyish, isIntish } from '../lib/numbers';
import { blankGroup } from '../lib/optionGroups';
import { useTaxRates, rateLabel } from '../lib/taxRates';
import SharedGroupDialog from './SharedGroupDialog';
import { __, _n, sprintf } from '../lib/i18n';

const labelSx = {
	textTransform: 'uppercase',
	fontSize: 11,
	fontWeight: 700,
	letterSpacing: '0.04em',
	color: tokens.muted,
	display: 'block',
};

const cardSx = { border: `1px solid ${ tokens.border }`, borderRadius: 2, p: 1.5, bgcolor: tokens.surface };

// Dish customizations: a list of groups. A "remove" group lists ingredients the
// diner can take off ("no onions"); a "choose" group offers options (base,
// sauce, toppings) with an optional +price and min/max selectable.
//
// An entry can also be a shared group ({ ref }), defined once and used by many
// dishes: editing it changes every dish, and "Copy for this dish" turns it into
// this dish's own group for a one-off tweak.
export default function ModifierEditor( {
	modifiers,
	onChange,
	shared = [],
	usage = () => 0,
	onCreateShared,
	onUpdateShared,
} ) {
	const byId = {};
	shared.forEach( ( g ) => {
		byId[ g.id ] = g;
	} );
	// A ref to a group deleted elsewhere is dropped from view (and on next save).
	const groups = ( modifiers || [] ).filter( ( g ) => ! ( g && g.ref ) || byId[ g.ref ] );
	const [ addAnchor, setAddAnchor ] = useState( null );
	const [ editing, setEditing ] = useState( null ); // shared group id

	const update = ( i, patch ) => onChange( groups.map( ( g, idx ) => ( idx === i ? { ...g, ...patch } : g ) ) );
	const replace = ( i, entry ) => onChange( groups.map( ( g, idx ) => ( idx === i ? entry : g ) ) );
	const addGroup = () => onChange( [ ...groups, blankGroup() ] );
	const addShared = ( id ) => onChange( [ ...groups, { ref: id } ] );
	const removeGroup = ( i ) => onChange( groups.filter( ( _, idx ) => idx !== i ) );
	const canShare = !! onCreateShared;
	const available = shared.filter( ( g ) => ! groups.some( ( e ) => e.ref === g.id ) );

	const saveAsShared = async ( i ) => {
		const g = groups[ i ];
		const created = await onCreateShared( {
			name: g.name,
			type: g.type,
			min: g.min,
			max: g.max,
			tax: g.tax || '',
			options: g.options || [],
		} );
		if ( created && created.id ) {
			replace( i, { ref: created.id } );
		}
	};
	const copyForDish = ( i ) => {
		const { id, ...rest } = byId[ groups[ i ].ref ];
		replace( i, JSON.parse( JSON.stringify( rest ) ) );
	};

	return (
		<Box>
			<Stack direction="row" justifyContent="space-between" alignItems="center" sx={ { mb: 0.75 } }>
				<Typography sx={ labelSx } component="span">{ __( 'Customizations' ) }</Typography>
				<Button
					size="small"
					startIcon={ <AddIcon /> }
					onClick={ ( e ) => ( canShare && shared.length ? setAddAnchor( e.currentTarget ) : addGroup() ) }
					sx={ { color: tokens.accent } }
				>
					{ __( 'Add' ) }
				</Button>
			</Stack>
			<Menu anchorEl={ addAnchor } open={ !! addAnchor } onClose={ () => setAddAnchor( null ) }>
				<MenuItem
					onClick={ () => {
						setAddAnchor( null );
						addGroup();
					} }
				>
					{ __( 'New for this dish' ) }
				</MenuItem>
				{ available.map( ( g ) => (
					<MenuItem
						key={ g.id }
						onClick={ () => {
							setAddAnchor( null );
							addShared( g.id );
						} }
					>
						<LinkIcon sx={ { fontSize: 16, mr: 1, color: tokens.muted2 } } />
						{ g.name || __( 'Untitled shared group' ) }
					</MenuItem>
				) ) }
				{ available.length === 0 && (
					<MenuItem disabled>{ __( 'All shared customizations are already on this dish' ) }</MenuItem>
				) }
			</Menu>

			{ groups.length === 0 && (
				<Typography sx={ { fontSize: 13, color: tokens.muted2 } }>
					{ __( 'Let diners tweak this dish — remove ingredients (“no onions”), or offer choices (base, sauce, extra toppings) with optional prices.' ) }
				</Typography>
			) }

			<Stack spacing={ 1.5 }>
				{ groups.map( ( g, gi ) =>
					g.ref ? (
						<SharedCard
							key={ 'ref-' + g.ref }
							g={ byId[ g.ref ] }
							usedBy={ usage( g.ref ) }
							onEdit={ () => setEditing( g.ref ) }
							onCopy={ () => copyForDish( gi ) }
							onRemove={ () => removeGroup( gi ) }
						/>
					) : (
						<Box key={ gi } sx={ cardSx }>
							<Stack direction="row" spacing={ 1 } alignItems="center" sx={ { mb: 1 } }>
								<TextField
									size="small"
									placeholder={ g.type === 'remove' ? __( 'Group (e.g. Ingredients)' ) : __( 'Group (e.g. Base)' ) }
									value={ g.name }
									onChange={ ( e ) => update( gi, { name: e.target.value } ) }
									sx={ { flex: 1 } }
								/>
								{ canShare && (
									<Tooltip title={ __( 'Save as shared, to reuse on other dishes' ) }>
										<IconButton size="small" aria-label={ __( 'Save as shared customization' ) } onClick={ () => saveAsShared( gi ) } sx={ { color: tokens.muted2 } }>
											<BookmarkAddOutlinedIcon fontSize="small" />
										</IconButton>
									</Tooltip>
								) }
								<IconButton size="small" aria-label={ __( 'Remove customization' ) } onClick={ () => removeGroup( gi ) } sx={ { color: tokens.muted2 } }>
									<DeleteOutlineIcon fontSize="small" />
								</IconButton>
							</Stack>
							<GroupFields g={ g } onPatch={ ( patch ) => update( gi, patch ) } />
						</Box>
					)
				) }
			</Stack>

			<SharedGroupDialog
				open={ !! editing && !! byId[ editing ] }
				group={ editing ? byId[ editing ] : null }
				usedBy={ editing ? usage( editing ) : 0 }
				onSave={ ( fields ) => onUpdateShared( editing, fields ) }
				onClose={ () => setEditing( null ) }
			/>
		</Box>
	);
}

// A one-line summary of a group's options, e.g. "Chips · Beans (+2.00) · Corn".
export function optionSummary( g ) {
	return ( g.options || [] )
		.map( ( o ) => ( g.type === 'choose' && o.price ? `${ o.label } (+${ o.price })` : o.label ) )
		.join( ' · ' );
}

// A shared group on a dish: read-only here (it belongs to every dish using it).
function SharedCard( { g, usedBy, onEdit, onCopy, onRemove } ) {
	let kind;
	if ( g.type === 'remove' ) {
		kind = __( 'Removable' );
	} else if ( g.min === g.max ) {
		kind = sprintf( __( 'Choose %s' ), g.max );
	} else if ( g.max ) {
		kind = sprintf( __( 'Choose %1$s–%2$s' ), g.min, g.max );
	} else {
		kind = sprintf( __( 'Choose %s–any' ), g.min );
	}
	return (
		<Box sx={ { ...cardSx, borderStyle: 'dashed', bgcolor: tokens.soft } }>
			<Stack direction="row" spacing={ 1 } alignItems="center" sx={ { mb: 0.5 } }>
				<LinkIcon sx={ { fontSize: 16, color: tokens.accent } } />
				<Typography sx={ { fontSize: 14, fontWeight: 600, color: tokens.ink, flex: 1, minWidth: 0 } }>
					{ g.name || __( 'Untitled shared group' ) }
				</Typography>
				<Tooltip title={ __( 'Edit for every dish using it' ) }>
					<IconButton size="small" aria-label={ __( 'Edit shared customization' ) } onClick={ onEdit } sx={ { color: tokens.muted2 } }>
						<EditIcon sx={ { fontSize: 16 } } />
					</IconButton>
				</Tooltip>
				<Tooltip title={ __( 'Copy for this dish only, to change it here without touching other dishes' ) }>
					<IconButton size="small" aria-label={ __( 'Copy for this dish only' ) } onClick={ onCopy } sx={ { color: tokens.muted2 } }>
						<ContentCopyIcon sx={ { fontSize: 16 } } />
					</IconButton>
				</Tooltip>
				<Tooltip title={ __( 'Take off this dish (other dishes keep it)' ) }>
					<IconButton size="small" aria-label={ __( 'Remove from this dish' ) } onClick={ onRemove } sx={ { color: tokens.muted2 } }>
						<DeleteOutlineIcon fontSize="small" />
					</IconButton>
				</Tooltip>
			</Stack>
			<Stack direction="row" spacing={ 0.75 } alignItems="center" flexWrap="wrap" useFlexGap sx={ { mb: 0.5, rowGap: 0.5 } }>
				<Chip size="small" label={ sprintf( _n( 'Shared · %d dish', 'Shared · %d dishes', usedBy ), usedBy ) } sx={ { height: 20, fontSize: 11, fontWeight: 600, bgcolor: tokens.surface, color: tokens.accent } } />
				<Chip size="small" label={ kind } sx={ { height: 20, fontSize: 11, bgcolor: tokens.surface, color: tokens.muted } } />
			</Stack>
			<Typography sx={ { fontSize: 12.5, color: tokens.muted } }>{ optionSummary( g ) || __( 'No options yet' ) }</Typography>
		</Box>
	);
}

// Type, min/max and the option rows of one group (shared by the dish editor
// and the shared-group dialog).
export function GroupFields( { g, onPatch } ) {
	const rates = useTaxRates();
	const setOpt = ( oi, patch ) => onPatch( { options: ( g.options || [] ).map( ( o, idx ) => ( idx === oi ? { ...o, ...patch } : o ) ) } );
	const addOpt = () => onPatch( { options: [ ...( g.options || [] ), { label: '', price: '' } ] } );
	const removeOpt = ( oi ) => onPatch( { options: ( g.options || [] ).filter( ( _, idx ) => idx !== oi ) } );
	return (
		<>
			<Stack direction="row" spacing={ 1.5 } alignItems="center" flexWrap="wrap" useFlexGap sx={ { mb: 1, rowGap: 1 } }>
				<ToggleButtonGroup
					size="small"
					exclusive
					value={ g.type }
					onChange={ ( e, v ) => v && onPatch( { type: v } ) }
				>
					<ToggleButton value="remove">{ __( 'Removable' ) }</ToggleButton>
					<ToggleButton value="choose">{ __( 'Choose' ) }</ToggleButton>
				</ToggleButtonGroup>
				{ g.type === 'choose' && (
					<>
						<TextField
							size="small"
							type="number"
							label={ __( 'Min' ) }
							value={ g.min }
							onChange={ ( e ) => onPatch( { min: Math.max( 0, parseInt( e.target.value, 10 ) || 0 ) } ) }
							sx={ { width: 74 } }
						/>
						<TextField
							size="small"
							type="number"
							label={ __( 'Max' ) }
							value={ g.max }
							onChange={ ( e ) => onPatch( { max: Math.max( 0, parseInt( e.target.value, 10 ) || 0 ) } ) }
							sx={ { width: 74 } }
						/>
						{ rates.length > 0 && (
							<TextField
								select
								size="small"
								label={ __( 'Tax' ) }
								value={ g.tax || '' }
								onChange={ ( e ) => onPatch( { tax: e.target.value } ) }
								sx={ { minWidth: 160 } }
								data-dk="group-tax"
							>
								<MenuItem value="">{ __( 'Same as the dish' ) }</MenuItem>
								{ rates.map( ( r ) => (
									<MenuItem key={ r.id } value={ r.id }>{ rateLabel( r ) }</MenuItem>
								) ) }
							</TextField>
						) }
					</>
				) }
			</Stack>

			<Stack spacing={ 0.75 }>
				{ ( g.options || [] ).map( ( o, oi ) => (
					<OptionRow
						key={ oi }
						g={ g }
						o={ o }
						rates={ rates }
						onChange={ ( patch ) => setOpt( oi, patch ) }
						onRemove={ () => removeOpt( oi ) }
					/>
				) ) }
				<Button size="small" startIcon={ <AddIcon /> } onClick={ addOpt } sx={ { alignSelf: 'flex-start', color: tokens.muted } }>
					{ __( 'Option' ) }
				</Button>
			</Stack>
		</>
	);
}

// One option row, with an optional (collapsed by default) cost + calories detail
// so ingredient-level pricing/nutrition stays subtle until you want it.
function OptionRow( { g, o, rates = [], onChange, onRemove } ) {
	const [ open, setOpen ] = React.useState( !! ( o.cost || o.calories || o.tax ) );
	const taxable = g.type === 'choose' && rates.length > 0;
	return (
		<Box>
			<Stack direction="row" spacing={ 1 } alignItems="center" flexWrap="wrap" useFlexGap sx={ { rowGap: 1 } }>
				<TextField
					size="small"
					placeholder={ g.type === 'remove' ? __( 'Ingredient (e.g. Onions)' ) : __( 'Option (e.g. Thin base)' ) }
					value={ o.label }
					onChange={ ( e ) => onChange( { label: e.target.value } ) }
					sx={ { flex: 1 } }
				/>
				{ g.type === 'choose' && (
					<TextField
						size="small"
						placeholder={ __( '+ price' ) }
						value={ o.price }
						error={ ! isMoneyish( o.price ) }
						onChange={ ( e ) => onChange( { price: e.target.value } ) }
						sx={ { width: 84 } }
					/>
				) }
				<IconButton size="small" title={ taxable ? __( 'Cost, calories and tax (optional)' ) : __( 'Cost & calories (optional)' ) } onClick={ () => setOpen( ( v ) => ! v ) } sx={ { color: open ? tokens.accent : tokens.muted2 } }>
					<TuneIcon sx={ { fontSize: 16 } } />
				</IconButton>
				<IconButton size="small" onClick={ onRemove } sx={ { color: tokens.muted2 } }>
					<DeleteOutlineIcon sx={ { fontSize: 16 } } />
				</IconButton>
			</Stack>
			{ open && (
				<Stack direction="row" spacing={ 1 } sx={ { mt: 0.75, pl: 0.5 } }>
					<TextField size="small" placeholder={ __( 'Cost' ) } value={ o.cost || '' } error={ ! isMoneyish( o.cost ) } onChange={ ( e ) => onChange( { cost: e.target.value } ) } sx={ { width: 100 } } />
					<TextField size="small" placeholder={ __( 'kcal' ) } value={ o.calories || '' } error={ ! isIntish( o.calories ) } onChange={ ( e ) => onChange( { calories: e.target.value } ) } sx={ { width: 100 } } />
					{ taxable && (
						<TextField select size="small" value={ o.tax || '' } onChange={ ( e ) => onChange( { tax: e.target.value } ) } sx={ { minWidth: 160 } } inputProps={ { 'aria-label': __( 'Tax for this option' ) } }>
							<MenuItem value="">{ __( 'Same as the group' ) }</MenuItem>
							{ rates.map( ( r ) => (
								<MenuItem key={ r.id } value={ r.id }>{ rateLabel( r ) }</MenuItem>
							) ) }
						</TextField>
					) }
				</Stack>
			) }
		</Box>
	);
}
