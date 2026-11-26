import React, { useEffect, useState } from 'react';
import { Box, Stack, Typography, Button, Chip } from '../ui';
import { tokens } from '../theme';
import { api } from '../api/client';
import Card from './ui/Card';
import { __, sprintf } from '../lib/i18n';

// What changed since this person last opened DineKit (every version they
// skipped, newest first), shown once on Home after an update. To-dos for this
// restaurant come first. "Got it" hides it for this person until the next
// update; the "What's new" link reopens the recent notes any time.
const KIND = {
	action: { label: __( 'To do' ), fg: tokens.amber, bg: tokens.amberSoft },
	important: { label: __( 'Important' ), fg: tokens.red, bg: tokens.redSoft },
	new: { label: __( 'New' ), fg: tokens.accentDark, bg: tokens.accentSoft },
	fix: { label: __( 'Fixed' ), fg: tokens.green, bg: tokens.greenSoft },
};

function Item( { item, navigate } ) {
	const k = KIND[ item.kind ] || KIND.new;
	return (
		<Stack direction="row" spacing={ 1.5 } alignItems="flex-start" sx={ { py: 1, borderBottom: `1px solid ${ tokens.soft }` } }>
			<Chip label={ k.label } size="small" sx={ { mt: 0.25, height: 20, fontSize: 11, fontWeight: 700, color: k.fg, bgcolor: k.bg, flexShrink: 0 } } />
			<Box sx={ { flex: 1, minWidth: 0 } }>
				<Typography sx={ { fontWeight: 650, fontSize: 14 } }>{ item.title }</Typography>
				<Typography sx={ { fontSize: 13, color: tokens.ink2 } }>{ item.text }</Typography>
			</Box>
			{ item.view && navigate && (
				<Button size="small" variant="text" onClick={ () => navigate( item.view ) } sx={ { flexShrink: 0 } }>{ __( 'Open' ) }</Button>
			) }
		</Stack>
	);
}

export default function WhatsNew( { navigate } ) {
	const [ notes, setNotes ] = useState( null );
	const [ all, setAll ] = useState( false );

	useEffect( () => {
		api.getWhatsNew().then( setNotes ).catch( () => setNotes( null ) );
	}, [] );

	const showAll = () => {
		setAll( true );
		api.getWhatsNew( true ).then( setNotes ).catch( () => {} );
	};
	const gotIt = () => {
		setNotes( null );
		setAll( false );
		api.seenWhatsNew().then( setNotes ).catch( () => {} );
	};

	const versions = ( notes && notes.versions ) || [];
	if ( ! versions.length ) {
		// Nothing new: a quiet link to the recent notes.
		return notes ? (
			<Box sx={ { mb: 2, textAlign: 'right' } }>
				<Button size="small" variant="text" onClick={ showAll } data-dk="whats-new-link">{ __( 'What’s new' ) }</Button>
			</Box>
		) : null;
	}
	const actions = notes.actions || [];
	const title = all || ! notes.since || notes.since === notes.current
		? __( 'What’s new in DineKit' )
		: sprintf( __( 'What’s new since you last opened DineKit (%s)' ), notes.since );

	return (
		<Box data-dk="whats-new"><Card sx={ { mb: 3, borderColor: tokens.accent } }>
			<Stack direction="row" alignItems="center" spacing={ 1 } sx={ { mb: 1 } }>
				<Typography sx={ { flex: 1, fontWeight: 700, fontSize: 16 } }>{ title }</Typography>
				<Button size="small" variant="contained" onClick={ gotIt } data-dk="whats-new-dismiss">{ __( 'Got it' ) }</Button>
			</Stack>
			{ actions.length > 0 && (
				<Box sx={ { mb: 1 } } data-dk="whats-new-actions">
					{ actions.map( ( item, i ) => <Item key={ 'a' + i } item={ item } navigate={ navigate } /> ) }
				</Box>
			) }
			{ versions.map( ( v ) => (
				<Box key={ v.version } sx={ { mt: 1 } } data-dk="whats-new-version">
					<Typography sx={ { fontSize: 12, fontWeight: 700, color: tokens.muted, textTransform: 'uppercase', letterSpacing: '0.04em' } }>
						{ sprintf( __( 'Version %s' ), v.version ) }
					</Typography>
					{ v.items.map( ( item, i ) => <Item key={ i } item={ item } navigate={ navigate } /> ) }
				</Box>
			) ) }
		</Card></Box>
	);
}
