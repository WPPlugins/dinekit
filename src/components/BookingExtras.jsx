import React, { useEffect, useState } from 'react';
import { Box, Stack, Typography, Button, TextField, Switch, IconButton, Tooltip } from '../ui';
import DeleteOutlineIcon from '@mui/icons-material/DeleteOutline';
import AddIcon from '@mui/icons-material/Add';
import { tokens } from '../theme';
import { api } from '../api/client';
import { __, sprintf } from '../lib/i18n';
import Card from './ui/Card';

// Booking settings, the extras: the restaurant's own questions, letting guests
// choose an area, blocking an area or a time for online bookings, and what
// happens before the visit (reminder, pre-order note, change or cancel).
// Everything here is off or empty until the restaurant sets it up.

const MAX_QUESTIONS = 8;
const TYPES = [
	{ value: 'text', label: __( 'A short answer' ) },
	{ value: 'yesno', label: __( 'Yes or no' ) },
	{ value: 'number', label: __( 'A number' ) },
	{ value: 'choice', label: __( 'Choose from a list' ) },
];

const head = ( title, sub ) => (
	<Box sx={ { mb: 1.5 } }>
		<Typography sx={ { fontWeight: 650, fontSize: 15 } }>{ title }</Typography>
		<Typography sx={ { fontSize: 13, color: tokens.muted } }>{ sub }</Typography>
	</Box>
);

const Line = ( { title, desc, children } ) => (
	<Stack direction={ { xs: 'column', sm: 'row' } } spacing={ 2 } alignItems={ { sm: 'center' } } sx={ { py: 1.25, borderTop: `1px solid ${ tokens.border }` } }>
		<Box sx={ { flex: 1, minWidth: 0 } }>
			<Typography sx={ { fontSize: 14, fontWeight: 600 } }>{ title }</Typography>
			<Typography sx={ { fontSize: 12.5, color: tokens.muted } }>{ desc }</Typography>
		</Box>
		<Box sx={ { flexShrink: 0 } }>{ children }</Box>
	</Stack>
);

export default function BookingExtras( { cfg, patch } ) {
	const [ areas, setAreas ] = useState( [] );
	const [ draft, setDraft ] = useState( { date: '', from: '', to: '', area: 0, note: '' } );
	useEffect( () => {
		api.getFloor().then( ( f ) => setAreas( ( f && f.areas ) || [] ) ).catch( () => {} );
	}, [] );

	const questions = cfg.questions || [];
	const blocks = cfg.blocks || [];
	const setQuestion = ( i, change ) => patch( { questions: questions.map( ( q, k ) => ( k === i ? { ...q, ...change } : q ) ) } );
	const areaName = ( id ) => ( areas.find( ( a ) => a.id === Number( id ) ) || {} ).name || __( 'an area that no longer exists' );
	const addBlock = () => {
		if ( ! draft.date ) {
			return;
		}
		patch( { blocks: [ ...blocks, { ...draft, area: Number( draft.area ) || 0 } ] } );
		setDraft( { date: '', from: '', to: '', area: 0, note: '' } );
	};

	return (
		<>
			{ /* ---- The restaurant's own questions ---- */ }
			<Card sx={ { p: 2.5 } }>
				{ head( __( 'Your own questions' ), __( 'Ask guests what you need to know when they book: a highchair, an occasion, how many children. Their answers show on the booking and in your emails.' ) ) }
				<Box data-dk="booking-questions">
					{ questions.map( ( q, i ) => (
						<Stack key={ q.id || i } direction={ { xs: 'column', md: 'row' } } spacing={ 1 } alignItems={ { md: 'flex-start' } } sx={ { py: 1, borderTop: `1px solid ${ tokens.border }` } } data-dk="booking-question">
							<TextField size="small" label={ __( 'Question' ) } value={ q.label } onChange={ ( e ) => setQuestion( i, { label: e.target.value } ) } sx={ { flex: 2, minWidth: 220 } } inputProps={ { maxLength: 120, 'data-dk': 'question-label' } } />
							<TextField select size="small" label={ __( 'Answered with' ) } value={ q.type || 'text' } onChange={ ( e ) => setQuestion( i, { type: e.target.value } ) } sx={ { width: 190 } } inputProps={ { 'data-dk': 'question-type' } }>
								{ TYPES.map( ( ty ) => <option key={ ty.value } value={ ty.value }>{ ty.label }</option> ) }
							</TextField>
							{ 'choice' === q.type && (
								<TextField size="small" label={ __( 'Answers to choose from' ) } placeholder={ __( 'Birthday, Anniversary, Business' ) } value={ Array.isArray( q.options ) ? q.options.join( ', ' ) : ( q.options || '' ) } onChange={ ( e ) => setQuestion( i, { options: e.target.value } ) } helperText={ __( 'Separate them with commas. At least two.' ) } sx={ { flex: 2, minWidth: 220 } } inputProps={ { 'data-dk': 'question-options' } } />
							) }
							<Box component="label" sx={ { display: 'flex', alignItems: 'center', gap: 0.75, fontSize: 13, pt: { md: 1 }, whiteSpace: 'nowrap', cursor: 'pointer' } }>
								<Box component="input" type="checkbox" checked={ !! q.required } onChange={ ( e ) => setQuestion( i, { required: e.target.checked } ) } />
								{ __( 'Must be answered' ) }
							</Box>
							<Tooltip title={ __( 'Remove this question' ) }>
								<IconButton size="small" aria-label={ __( 'Remove this question' ) } onClick={ () => patch( { questions: questions.filter( ( _, k ) => k !== i ) } ) } sx={ { color: tokens.muted, mt: { md: 0.5 } } }>
									<DeleteOutlineIcon fontSize="small" />
								</IconButton>
							</Tooltip>
						</Stack>
					) ) }
				</Box>
				{ questions.length < MAX_QUESTIONS ? (
					<Button size="small" variant="outlined" startIcon={ <AddIcon /> } onClick={ () => patch( { questions: [ ...questions, { id: '', label: '', type: 'text', options: [], required: false } ] } ) } sx={ { mt: 1 } } data-dk="question-add">
						{ __( 'Add a question' ) }
					</Button>
				) : (
					<Typography sx={ { fontSize: 12.5, color: tokens.muted2, mt: 1 } }>{ sprintf( __( 'You can ask up to %d questions.' ), MAX_QUESTIONS ) }</Typography>
				) }
				<Typography sx={ { fontSize: 12, color: tokens.muted2, mt: 1 } }>
					{ __( 'A question with nothing typed in it is not shown to guests.' ) }
				</Typography>
			</Card>

			{ /* ---- Areas and blocks ---- */ }
			<Card sx={ { p: 2.5 } }>
				{ head( __( 'Areas and closed times' ), __( 'Let guests ask for a part of your restaurant, and keep an area, or the whole place, free of online bookings for a private party.' ) ) }
				<Line
					title={ __( 'Let guests choose where to sit' ) }
					desc={ __( 'Adds “Where would you like to sit?” to the booking form, with the areas from your floor plan and “No preference”. A guest who picks an area is only given a table there. Shown once you have two or more areas with tables.' ) }
				>
					<Switch checked={ !! cfg.guest_area } onChange={ ( e ) => patch( { guest_area: e.target.checked } ) } data-dk="booking-guest-area" />
				</Line>
				<Box sx={ { borderTop: `1px solid ${ tokens.border }`, pt: 1.5 } }>
					<Typography sx={ { fontSize: 14, fontWeight: 600 } }>{ __( 'Block online bookings' ) }</Typography>
					<Typography sx={ { fontSize: 12.5, color: tokens.muted, mb: 1 } }>
						{ __( 'For a private function or a room that is closed. Guests cannot book online there during that time. Leave the times empty to block the whole day. You can still add bookings yourself.' ) }
					</Typography>
					<Box data-dk="booking-blocks">
						{ blocks.map( ( b, i ) => (
							<Stack key={ b.id || i } direction="row" spacing={ 1 } alignItems="center" sx={ { py: 0.5, fontSize: 13.5 } } data-dk="booking-block">
								<Box sx={ { flex: 1 } }>
									<strong>{ b.date }</strong>
									{ ' · ' }{ '00:00' === b.from && '23:59' === b.to ? __( 'all day' ) : `${ b.from }–${ b.to }` }
									{ ' · ' }{ Number( b.area ) ? areaName( b.area ) : __( 'the whole restaurant' ) }
									{ b.note ? ` · ${ b.note }` : '' }
								</Box>
								<Tooltip title={ __( 'Remove this block' ) }>
									<IconButton size="small" aria-label={ __( 'Remove this block' ) } onClick={ () => patch( { blocks: blocks.filter( ( _, k ) => k !== i ) } ) } sx={ { color: tokens.muted } }>
										<DeleteOutlineIcon fontSize="small" />
									</IconButton>
								</Tooltip>
							</Stack>
						) ) }
					</Box>
					<Stack direction="row" spacing={ 1 } flexWrap="wrap" useFlexGap alignItems="flex-start" sx={ { mt: 1 } }>
						<TextField size="small" type="date" label={ __( 'Date' ) } value={ draft.date } onChange={ ( e ) => setDraft( { ...draft, date: e.target.value } ) } InputLabelProps={ { shrink: true } } inputProps={ { 'data-dk': 'block-date' } } sx={ { width: 170 } } />
						<TextField size="small" type="time" label={ __( 'From' ) } value={ draft.from } onChange={ ( e ) => setDraft( { ...draft, from: e.target.value } ) } InputLabelProps={ { shrink: true } } inputProps={ { 'data-dk': 'block-from' } } sx={ { width: 130 } } />
						<TextField size="small" type="time" label={ __( 'Until' ) } value={ draft.to } onChange={ ( e ) => setDraft( { ...draft, to: e.target.value } ) } InputLabelProps={ { shrink: true } } inputProps={ { 'data-dk': 'block-to' } } sx={ { width: 130 } } />
						<TextField select size="small" label={ __( 'Where' ) } value={ String( draft.area ) } onChange={ ( e ) => setDraft( { ...draft, area: e.target.value } ) } inputProps={ { 'data-dk': 'block-area' } } sx={ { width: 200 } }>
							<option value="0">{ __( 'The whole restaurant' ) }</option>
							{ areas.map( ( a ) => <option key={ a.id } value={ String( a.id ) }>{ a.name }</option> ) }
						</TextField>
						<TextField size="small" label={ __( 'Note for you (optional)' ) } value={ draft.note } onChange={ ( e ) => setDraft( { ...draft, note: e.target.value } ) } inputProps={ { maxLength: 80, 'data-dk': 'block-note' } } sx={ { flex: 1, minWidth: 180 } } />
						<Button variant="outlined" disabled={ ! draft.date || ( !! draft.from !== !! draft.to ) || ( !! draft.from && draft.to <= draft.from ) } onClick={ addBlock } data-dk="block-add">{ __( 'Add block' ) }</Button>
					</Stack>
				</Box>
			</Card>

			{ /* ---- Before the visit ---- */ }
			<Card sx={ { p: 2.5 } }>
				{ head( __( 'Before the visit' ), __( 'Fewer no-shows, and less time on the phone.' ) ) }
				<Line
					title={ __( 'Remind guests by email' ) }
					desc={ __( 'Sends a reminder for confirmed bookings this many hours before they arrive. 24 is a good choice. 0 = no reminder.' ) }
				>
					<TextField type="number" size="small" value={ cfg.reminder_hours != null ? cfg.reminder_hours : 0 } onChange={ ( e ) => patch( { reminder_hours: Math.max( 0, Math.min( 168, parseInt( e.target.value, 10 ) || 0 ) ) } ) } sx={ { width: 110 } } inputProps={ { min: 0, max: 168, 'data-dk': 'booking-reminder-hours' } } />
				</Line>
				<Line
					title={ __( 'Let guests change or cancel their booking' ) }
					desc={ __( 'Their emails get a link to a page where they can cancel, or pick a new date and time. You are emailed when they do. Their confirmation also gets an “Add to your calendar” link.' ) }
				>
					<Switch checked={ !! cfg.guest_manage } onChange={ ( e ) => patch( { guest_manage: e.target.checked } ) } data-dk="booking-guest-manage" />
				</Line>
				{ !! cfg.guest_manage && (
					<Line
						title={ __( 'Until how long before?' ) }
						desc={ __( 'Hours before the booking after which a guest has to contact you instead. 0 = right up to the booking time.' ) }
					>
						<TextField type="number" size="small" value={ cfg.guest_manage_hours != null ? cfg.guest_manage_hours : 2 } onChange={ ( e ) => patch( { guest_manage_hours: Math.max( 0, Math.min( 168, parseInt( e.target.value, 10 ) || 0 ) ) } ) } sx={ { width: 110 } } inputProps={ { min: 0, max: 168, 'data-dk': 'booking-manage-hours' } } />
					</Line>
				) }
				<Line
					title={ __( 'Ask large parties to pre-order' ) }
					desc={ __( 'Parties of this size or more are shown your note when they book and in their emails, and the booking is marked “Pre-order asked”. 0 = never.' ) }
				>
					<TextField type="number" size="small" value={ cfg.preorder_party != null ? cfg.preorder_party : 0 } onChange={ ( e ) => patch( { preorder_party: Math.max( 0, Math.min( 100, parseInt( e.target.value, 10 ) || 0 ) ) } ) } sx={ { width: 110 } } inputProps={ { min: 0, max: 100, 'data-dk': 'booking-preorder-party' } } />
				</Line>
				{ Number( cfg.preorder_party ) > 0 && (
					<TextField
						multiline
						minRows={ 2 }
						fullWidth
						size="small"
						label={ __( 'What to tell them' ) }
						placeholder={ __( 'For parties of 10 or more we ask you to choose your food in advance. Please use this link: https://…' ) }
						value={ cfg.preorder_note || '' }
						onChange={ ( e ) => patch( { preorder_note: e.target.value } ) }
						helperText={ __( 'You can paste a web address, for example the link to your set-menu event or a menu page. Nothing is shown if this is empty.' ) }
						inputProps={ { maxLength: 500, 'data-dk': 'booking-preorder-note' } }
						sx={ { mt: 1 } }
					/>
				) }
			</Card>
		</>
	);
}
