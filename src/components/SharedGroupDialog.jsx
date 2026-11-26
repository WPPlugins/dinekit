import React, { useEffect, useState } from 'react';
import { Modal, Box, Stack, Typography, TextField, Button, Alert } from '../ui';
import { tokens } from '../theme';
import { GroupFields } from './ModifierEditor';
import { __, sprintf } from '../lib/i18n';

// Edit one shared customization group. Changes apply to every dish that uses
// it, so this saves on an explicit button and says how many dishes follow.
export default function SharedGroupDialog( { open, group, usedBy = 0, onSave, onClose } ) {
	const [ draft, setDraft ] = useState( group );
	const [ busy, setBusy ] = useState( false );

	useEffect( () => {
		if ( open ) {
			setDraft( group );
		}
	}, [ open, group && group.id ] ); // eslint-disable-line react-hooks/exhaustive-deps

	if ( ! open || ! draft ) {
		return null;
	}

	const patch = ( p ) => setDraft( ( d ) => ( { ...d, ...p } ) );
	const save = async () => {
		setBusy( true );
		try {
			const { id, ...fields } = draft;
			await onSave( fields );
			onClose();
		} catch ( e ) {
			// The store already showed the error toast; keep the dialog open.
		} finally {
			setBusy( false );
		}
	};

	return (
		<Modal open onClose={ busy ? undefined : onClose } sx={ { maxWidth: 560, width: '100%' } }>
			<Box sx={ { p: 3 } }>
				<Typography sx={ { fontSize: 16, fontWeight: 650, color: tokens.ink, mb: 0.5 } }>
					{ __( 'Shared customization' ) }
				</Typography>
				<Typography sx={ { fontSize: 13, color: tokens.muted, mb: 2 } }>
					{ __( 'Set it up once and add it to as many dishes as you like.' ) }
				</Typography>
				{ usedBy > 1 && (
					<Alert severity="info" sx={ { mb: 2 } }>
						{ sprintf( __( 'Used by %d dishes. Your changes apply to all of them. Past orders keep the prices they were placed at.' ), usedBy ) }
					</Alert>
				) }
				<TextField
					size="small"
					fullWidth
					label={ __( 'Name guests see' ) }
					placeholder={ draft.type === 'remove' ? __( 'e.g. Ingredients' ) : __( 'e.g. Choose your side' ) }
					value={ draft.name }
					onChange={ ( e ) => patch( { name: e.target.value } ) }
					sx={ { mb: 1.5 } }
				/>
				<GroupFields g={ draft } onPatch={ patch } />
				<Stack direction="row" spacing={ 1 } justifyContent="flex-end" sx={ { mt: 2.5 } }>
					<Button onClick={ onClose } disabled={ busy } sx={ { color: tokens.muted } }>
						{ __( 'Cancel' ) }
					</Button>
					<Button variant="contained" onClick={ save } disabled={ busy }>
						{ busy ? __( 'Saving…' ) : __( 'Save' ) }
					</Button>
				</Stack>
			</Box>
		</Modal>
	);
}
