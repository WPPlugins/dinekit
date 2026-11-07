import React, { useMemo, useState } from 'react';
import { Box, Stack, Typography, Button, Collapse, IconButton, Checkbox, Modal } from '../ui';
import KeyboardArrowDownIcon from '@mui/icons-material/KeyboardArrowDown';
import LinkIcon from '@mui/icons-material/Link';
import AddIcon from '@mui/icons-material/Add';
import EditIcon from '@mui/icons-material/Edit';
import DeleteOutlineIcon from '@mui/icons-material/DeleteOutline';
import PlaylistAddIcon from '@mui/icons-material/PlaylistAdd';
import { tokens } from '../theme';
import { usageCount, sourceOf } from '../lib/optionGroups';
import SharedGroupDialog from './SharedGroupDialog';
import ConfirmDialog from './ui/ConfirmDialog';
import { optionSummary } from './ModifierEditor';

const NEW = '__new__';

const deleteMessage = ( n ) => {
	if ( ! n ) {
		return 'No dishes use it. Past orders are not affected.';
	}
	return `It will be taken off ${ n === 1 ? '1 dish' : `all ${ n } dishes` } that use it. Past orders are not affected.`;
};

// Shared customizations ("Choose your side", "Add extras", "Sauce"): set up
// once, add to many dishes, edit once to change them all. Dishes hold a link to
// the group, not a copy. Collapsed by default, like Archived dishes.
export default function SharedCustomizations( { store } ) {
	const { data } = store;
	const groups = data.optionGroups || [];
	const [ open, setOpen ] = useState( false );
	const [ editing, setEditing ] = useState( null ); // id | NEW
	const [ assigning, setAssigning ] = useState( null );
	const [ deleting, setDeleting ] = useState( null );
	const [ busy, setBusy ] = useState( false );

	if ( ! data.items || ! data.items.length ) {
		return null;
	}

	const byId = {};
	groups.forEach( ( g ) => {
		byId[ g.id ] = g;
	} );
	const blank = { name: '', type: 'choose', min: 1, max: 1, options: [ { label: '', price: '' } ] };

	const remove = async () => {
		setBusy( true );
		try {
			await store.deleteOptionGroup( deleting );
			setDeleting( null );
		} finally {
			setBusy( false );
		}
	};

	return (
		<Box sx={ { mt: 3, border: `1px solid ${ tokens.border }`, borderRadius: '12px', bgcolor: tokens.surface } }>
			<Stack
				direction="row"
				alignItems="center"
				spacing={ 1 }
				onClick={ () => setOpen( ( o ) => ! o ) }
				sx={ { px: 2, py: 1.25, cursor: 'pointer', borderRadius: '12px' } }
			>
				<LinkIcon sx={ { fontSize: 18, color: tokens.muted2 } } />
				<Typography sx={ { fontWeight: 600, fontSize: 14, color: tokens.ink2, flex: 1 } }>
					Shared customizations ({ groups.length })
				</Typography>
				<Typography sx={ { fontSize: 12.5, color: tokens.muted2, display: { xs: 'none', sm: 'block' } } }>
					Set up once, add to many dishes
				</Typography>
				<IconButton size="small" aria-label={ open ? 'Collapse' : 'Expand' }>
					<KeyboardArrowDownIcon
						sx={ { fontSize: 20, color: tokens.muted, transform: open ? 'none' : 'rotate(-90deg)', transition: 'transform .15s' } }
					/>
				</IconButton>
			</Stack>

			<Collapse in={ open }>
				<Box sx={ { borderTop: `1px solid ${ tokens.border }` } }>
					<Typography sx={ { fontSize: 13, color: tokens.muted, px: 2, pt: 1.5 } }>
						Sides, sauces, extras or ingredients you offer on lots of dishes. Change a price here and
						every dish using it changes too. Past orders keep the prices they were placed at.
					</Typography>
					{ groups.map( ( g ) => {
						const n = usageCount( data.items, g.id );
						return (
							<Stack
								key={ g.id }
								direction="row"
								alignItems="center"
								spacing={ 1 }
								sx={ { px: 2, py: 1.25, borderBottom: `1px solid ${ tokens.soft }` } }
							>
								<Box sx={ { flex: 1, minWidth: 0 } }>
									<Typography sx={ { fontSize: 14, fontWeight: 600, color: tokens.ink } }>
										{ g.name || 'Untitled shared group' }
									</Typography>
									<Typography sx={ { fontSize: 12.5, color: tokens.muted, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' } }>
										{ `Used by ${ n } dish${ n === 1 ? '' : 'es' }` }
										{ optionSummary( g ) ? ` · ${ optionSummary( g ) }` : '' }
									</Typography>
								</Box>
								<Button size="small" variant="outlined" startIcon={ <PlaylistAddIcon sx={ { fontSize: 16 } } /> } onClick={ () => setAssigning( g.id ) }>
									Add to dishes
								</Button>
								<IconButton size="small" aria-label="Edit shared customization" onClick={ () => setEditing( g.id ) } sx={ { color: tokens.muted2 } }>
									<EditIcon sx={ { fontSize: 16 } } />
								</IconButton>
								<IconButton size="small" aria-label="Delete shared customization" onClick={ () => setDeleting( g.id ) } sx={ { color: tokens.muted2, '&:hover': { color: tokens.red } } }>
									<DeleteOutlineIcon fontSize="small" />
								</IconButton>
							</Stack>
						);
					} ) }
					<Box sx={ { px: 2, py: 1.25 } }>
						<Button size="small" startIcon={ <AddIcon /> } onClick={ () => setEditing( NEW ) } sx={ { color: tokens.accent } }>
							New shared customization
						</Button>
					</Box>
				</Box>
			</Collapse>

			<SharedGroupDialog
				open={ !! editing }
				group={ editing === NEW ? { id: NEW, ...blank } : byId[ editing ] }
				usedBy={ editing && editing !== NEW ? usageCount( data.items, editing ) : 0 }
				onSave={ ( fields ) => ( editing === NEW ? store.createOptionGroup( fields ) : store.updateOptionGroup( editing, fields ) ) }
				onClose={ () => setEditing( null ) }
			/>

			{ assigning && byId[ assigning ] && (
				<AssignDialog store={ store } group={ byId[ assigning ] } onClose={ () => setAssigning( null ) } />
			) }

			<ConfirmDialog
				open={ !! deleting }
				title={ `Delete “${ ( byId[ deleting ] || {} ).name || 'Untitled shared group' }”?` }
				message={ deleteMessage( deleting ? usageCount( data.items, deleting ) : 0 ) }
				busy={ busy }
				onConfirm={ remove }
				onCancel={ () => setDeleting( null ) }
			/>
		</Box>
	);
}

// Tick dishes, or a whole section at once, to add the shared group to them.
// Dishes that already have it show ticked and can't be unticked here (take it
// off in the dish itself).
function AssignDialog( { store, group, onClose } ) {
	const { data } = store;
	const has = ( it ) => sourceOf( it ).some( ( e ) => e && e.ref === group.id );
	const [ picked, setPicked ] = useState( () => new Set() );
	const [ busy, setBusy ] = useState( false );

	// Dishes by section, in builder order; dishes without a section last.
	const blocks = useMemo( () => {
		const menuName = {};
		( data.menus || [] ).forEach( ( m ) => {
			menuName[ m.id ] = m.name;
		} );
		const out = ( data.sections || [] ).map( ( s ) => ( {
			key: 's' + s.id,
			title: s.name + ( s.menu && menuName[ s.menu ] && ( data.menus || [] ).length > 1 ? ` (${ menuName[ s.menu ] })` : '' ),
			items: data.items.filter( ( it ) => ( it.sections || [] ).map( Number ).includes( Number( s.id ) ) ),
		} ) );
		const loose = data.items.filter( ( it ) => ! ( it.sections || [] ).length );
		if ( loose.length ) {
			out.push( { key: 'none', title: 'Not in a section', items: loose } );
		}
		return out.filter( ( b ) => b.items.length );
	}, [ data.items, data.sections, data.menus ] );

	const toggle = ( ids, on ) =>
		setPicked( ( prev ) => {
			const next = new Set( prev );
			ids.forEach( ( id ) => ( on ? next.add( id ) : next.delete( id ) ) );
			return next;
		} );

	const save = async () => {
		setBusy( true );
		try {
			await store.assignOptionGroup( group.id, [ ...picked ] );
			onClose();
		} catch ( e ) {
			// Toast already shown by the store.
		} finally {
			setBusy( false );
		}
	};

	return (
		<Modal open onClose={ busy ? undefined : onClose } sx={ { maxWidth: 520, width: '100%' } }>
			<Box sx={ { p: 3 } }>
				<Typography sx={ { fontSize: 16, fontWeight: 650, color: tokens.ink, mb: 0.5 } }>
					{ `Add “${ group.name || 'Untitled shared group' }” to dishes` }
				</Typography>
				<Typography sx={ { fontSize: 13, color: tokens.muted, mb: 1.5 } }>
					Tick a section to add it to every dish in that section, or pick dishes one by one.
					Dishes you add to a section later won’t get it automatically.
				</Typography>
				<Box sx={ { maxHeight: '50vh', overflowY: 'auto', border: `1px solid ${ tokens.border }`, borderRadius: '8px' } }>
					{ blocks.map( ( b ) => {
						const free = b.items.filter( ( it ) => ! has( it ) ).map( ( it ) => it.id );
						const allOn = free.length > 0 && free.every( ( id ) => picked.has( id ) );
						return (
							<Box key={ b.key } sx={ { borderBottom: `1px solid ${ tokens.soft }` } }>
								<Stack direction="row" alignItems="center" spacing={ 0.5 } sx={ { px: 1, py: 0.5, bgcolor: tokens.soft } }>
									<Checkbox
										size="small"
										checked={ free.length === 0 || allOn }
										disabled={ free.length === 0 }
										onChange={ ( e ) => toggle( free, e.target.checked ) }
										aria-label={ `Every dish in ${ b.title }` }
									/>
									<Typography sx={ { fontSize: 13, fontWeight: 650, color: tokens.ink2 } }>{ b.title }</Typography>
								</Stack>
								{ b.items.map( ( it ) => (
									<Stack key={ it.id } direction="row" alignItems="center" spacing={ 0.5 } sx={ { px: 1, pl: 3 } }>
										<Checkbox
											size="small"
											checked={ has( it ) || picked.has( it.id ) }
											disabled={ has( it ) }
											onChange={ ( e ) => toggle( [ it.id ], e.target.checked ) }
											aria-label={ it.title || 'Untitled item' }
										/>
										<Typography sx={ { fontSize: 13.5, color: has( it ) ? tokens.muted2 : tokens.ink } }>
											{ it.title || 'Untitled item' }
											{ has( it ) ? ' · already has it' : '' }
										</Typography>
									</Stack>
								) ) }
							</Box>
						);
					} ) }
				</Box>
				<Stack direction="row" spacing={ 1 } justifyContent="flex-end" sx={ { mt: 2 } }>
					<Button onClick={ onClose } disabled={ busy } sx={ { color: tokens.muted } }>
						Cancel
					</Button>
					<Button variant="contained" onClick={ save } disabled={ busy || ! picked.size }>
						{ busy ? 'Adding…' : picked.size ? `Add to ${ picked.size } dish${ picked.size === 1 ? '' : 'es' }` : 'Add' }
					</Button>
				</Stack>
			</Box>
		</Modal>
	);
}
