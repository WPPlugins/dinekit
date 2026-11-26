import React, { useEffect, useRef, useState } from 'react';
import { Box, Stack, Typography, TextField, Button, Chip, CircularProgress, Alert, Switch, IconButton, Tooltip, ToggleButton, ToggleButtonGroup } from '../ui';
import DeleteOutlineIcon from '@mui/icons-material/DeleteOutline';
import { tokens } from '../theme';
import { api } from '../api/client';
import { __, sprintf } from '../lib/i18n';
import Page from './ui/Page';
import PageHeader from './ui/PageHeader';
import Card from './ui/Card';
import ConfirmDialog from './ui/ConfirmDialog';
import { useToast } from './Toast';
import LanguageMenuText from './LanguageMenuText';
import LanguageOwnText from './LanguageOwnText';

// Languages restaurants ask for most, named the way a guest would look for them.
// Anything else can be typed in: a name and a short code.
/* eslint-disable prettier/prettier */
const COMMON = [
	[ 'en', 'English' ], [ 'de', 'Deutsch' ], [ 'fr', 'Français' ], [ 'es', 'Español' ], [ 'it', 'Italiano' ], // wording-ignore
	[ 'pt', 'Português' ], [ 'nl', 'Nederlands' ], [ 'pl', 'Polski' ], [ 'cs', 'Čeština' ], [ 'sk', 'Slovenčina' ], // wording-ignore
	[ 'hu', 'Magyar' ], [ 'uk', 'Українська' ], [ 'ru', 'Русский' ], [ 'el', 'Ελληνικά' ], [ 'tr', 'Türkçe' ], // wording-ignore
	[ 'ar', 'العربية' ], [ 'he', 'עברית' ], [ 'zh', '中文' ], [ 'ja', '日本語' ], [ 'ko', '한국어' ], // wording-ignore
	[ 'vi', 'Tiếng Việt' ], [ 'th', 'ไทย' ], [ 'hi', 'हिन्दी' ], [ 'sv', 'Svenska' ], [ 'da', 'Dansk' ], // wording-ignore
];
/* eslint-enable prettier/prettier */

const cleanCode = ( v ) => String( v || '' ).trim().toLowerCase().replace( /_/g, '-' );
const validCode = ( v ) => /^[a-z]{2,3}(-[a-z0-9]{2,8})?$/.test( v );

function Row( { label, hint, children } ) {
	return (
		<Stack direction="row" spacing={ 2 } alignItems="flex-start" flexWrap="wrap" useFlexGap sx={ { py: 1.5, borderTop: `1px solid ${ tokens.border }` } }>
			<Box sx={ { flex: '1 1 260px', minWidth: 0 } }>
				<Typography sx={ { fontSize: 13.5, fontWeight: 600, color: tokens.ink } }>{ label }</Typography>
				{ hint && <Typography sx={ { fontSize: 12.5, color: tokens.muted, mt: 0.25 } }>{ hint }</Typography> }
			</Box>
			<Box sx={ { flex: '1 1 260px', minWidth: 0 } }>{ children }</Box>
		</Stack>
	);
}

export default function LanguagesView( { navigate } ) {
	const toast = useToast();
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ pick, setPick ] = useState( '' );
	const [ name, setName ] = useState( '' );
	const [ code, setCode ] = useState( '' );
	const [ sourceName, setSourceName ] = useState( '' );
	const [ active, setActive ] = useState( '' );
	const [ tab, setTab ] = useState( 'menu' );
	const [ removing, setRemoving ] = useState( null );
	const [ report, setReport ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const fileRef = useRef( null );

	const take = ( d ) => {
		setData( d );
		setSourceName( d.sourceName || '' );
		setActive( ( cur ) => ( ( d.languages || [] ).some( ( l ) => l.code === cur ) ? cur : ( ( d.languages || [] )[ 0 ] || {} ).code || '' ) );
	};

	useEffect( () => {
		api.getLanguages().then( take ).catch( ( e ) => setError( e.message ) );
	}, [] );

	const refresh = () => api.getLanguages().then( ( d ) => setData( ( cur ) => ( cur ? { ...cur, progress: d.progress } : d ) ) ).catch( () => {} );

	const save = ( body, done ) => {
		setBusy( true );
		return api.saveLanguages( body )
			.then( ( d ) => {
				take( d );
				if ( done ) {
					done( d );
				}
			} )
			.catch( ( e ) => toast.error( __( 'Couldn’t save your languages' ), e.message ) )
			.finally( () => setBusy( false ) );
	};

	if ( error ) {
		return <Page><Alert severity="error">{ error }</Alert></Page>;
	}
	if ( ! data ) {
		return <Page><Box sx={ { display: 'flex', justifyContent: 'center', mt: 8 } }><CircularProgress /></Box></Page>;
	}

	const langs = data.languages || [];
	const used = langs.map( ( l ) => l.code );
	const offer = COMMON.filter( ( c ) => ! used.includes( c[ 0 ] ) );
	const other = '_other' === pick;
	const newCode = other ? cleanCode( code ) : pick;
	const newName = other ? name.trim() : ( ( COMMON.find( ( c ) => c[ 0 ] === pick ) || [] )[ 1 ] || '' );
	const canAdd = !! newCode && validCode( newCode ) && !! newName && ! used.includes( newCode ) && langs.length < ( data.max || 12 );

	const add = () => {
		if ( ! canAdd ) {
			return;
		}
		// DineKit itself is written in English, so English needs no translating.
		const builtin = 'en' === newCode.split( '-' )[ 0 ];
		save( { languages: [ ...langs, { code: newCode, name: newName, guest: false, builtin } ] }, () => {
			setActive( newCode );
			setPick( '' );
			setName( '' );
			setCode( '' );
		} );
	};

	const patchLang = ( c, patch ) => save( { languages: langs.map( ( l ) => ( l.code === c ? { ...l, ...patch } : l ) ) } );

	const exportFile = ( what ) => {
		api.exportLanguages( used, what )
			.then( ( res ) => {
				const blob = new Blob( [ res.csv ], { type: 'text/csv;charset=utf-8;' } );
				const a = document.createElement( 'a' );
				a.href = URL.createObjectURL( blob );
				a.download = res.filename || 'dinekit-translations.csv'; // wording-ignore
				a.click();
				URL.revokeObjectURL( a.href );
			} )
			.catch( ( e ) => toast.error( __( 'Couldn’t make the spreadsheet' ), e.message ) );
	};

	const importFile = ( file ) => {
		if ( ! file ) {
			return;
		}
		setBusy( true );
		file.text()
			.then( ( txt ) => api.importLanguages( txt ) )
			.then( ( d ) => {
				setReport( d );
				if ( d.settings ) {
					take( d.settings );
				}
				// Reload the open list so the imported text shows.
				setActive( ( cur ) => { setTimeout( () => setActive( cur ), 0 ); return ''; } );
			} )
			.catch( ( e ) => toast.error( __( 'That file couldn’t be imported' ), e.message ) )
			.finally( () => setBusy( false ) );
	};

	const current = langs.find( ( l ) => l.code === active );
	const guestCount = langs.filter( ( l ) => l.guest ).length;
	const addBorder = langs.length ? `1px solid ${ tokens.border }` : 'none'; // wording-ignore

	return (
		<Page>
			<PageHeader
				title={ __( 'Languages' ) }
				subtitle={ __( 'Show your menu and your order pages in more than one language. Your menu stays exactly as you wrote it: a guest who picks another language sees your translation, and anything you have not translated yet is shown as you wrote it. Prices, options and orders never change.' ) }
			/>

			<Card sx={ { mb: 2 } }>
				<Typography sx={ { fontWeight: 650, fontSize: 15 } }>{ __( 'Your languages' ) }</Typography>
				<Typography sx={ { color: tokens.muted, fontSize: 13.5, mt: 0.5, mb: 1.5 } }>
					{ langs.length
						? __( 'Translate a language first, then switch it on for guests when you are happy with it.' )
						: __( 'Add the first language you want to offer besides your own. Nothing changes for guests until you switch a language on.' ) }
				</Typography>

				{ langs.map( ( l ) => {
					const p = ( data.progress || {} )[ l.code ] || { menu: { total: 0, done: 0, review: 0 }, text: { total: 0, done: 0 } };
					return (
						<Stack key={ l.code } data-dk="lang-item" data-code={ l.code } direction="row" spacing={ 2 } alignItems="center" flexWrap="wrap" useFlexGap sx={ { py: 1.25, borderTop: `1px solid ${ tokens.border }` } }>
							<Box sx={ { flex: '1 1 220px', minWidth: 0 } }>
								<Stack direction="row" spacing={ 1 } alignItems="center" flexWrap="wrap" useFlexGap>
									<Typography sx={ { fontSize: 14.5, fontWeight: 650, color: tokens.ink } }>{ l.name }</Typography>
									<Chip size="small" label={ l.code } />
								</Stack>
								<Typography sx={ { fontSize: 12.5, color: tokens.muted, mt: 0.25 } }>
									{ sprintf( __( 'Menu: %1$d of %2$d translated' ), p.menu.done, p.menu.total ) }
									{ p.menu.review > 0 && ' · ' + sprintf( __( '%d to review' ), p.menu.review ) }
									{ ' · ' }
									{ l.builtin ? __( 'DineKit’s own text: English, ready' ) : sprintf( __( 'DineKit’s own text: guest pages %1$d of %2$d, staff screens %3$d of %4$d' ), p.text.done, p.text.total, ( p.staff || {} ).done || 0, ( p.staff || {} ).total || 0 ) }
								</Typography>
							</Box>
							<Stack direction="row" spacing={ 1 } alignItems="center">
								<Switch checked={ !! l.guest } disabled={ busy } onChange={ ( e ) => patchLang( l.code, { guest: e.target.checked } ) } aria-label={ sprintf( __( 'Guests can choose %s' ), l.name ) } />
								<Typography sx={ { fontSize: 13.5, fontWeight: 600, minWidth: 150 } }>{ l.guest ? __( 'Guests can choose it' ) : __( 'Hidden from guests' ) }</Typography>
							</Stack>
							<Button size="small" variant={ active === l.code ? 'contained' : 'outlined' } onClick={ () => setActive( l.code ) }>{ __( 'Translate' ) }</Button>
							<Tooltip title={ __( 'Remove this language' ) }>
								<IconButton size="small" onClick={ () => setRemoving( l ) } aria-label={ sprintf( __( 'Remove %s' ), l.name ) }>
									<DeleteOutlineIcon fontSize="small" />
								</IconButton>
							</Tooltip>
						</Stack>
					);
				} ) }

				<Stack direction="row" spacing={ 1.5 } alignItems="flex-start" flexWrap="wrap" useFlexGap sx={ { pt: 2, borderTop: addBorder } }>
					<TextField select size="small" value={ pick } onChange={ ( e ) => setPick( e.target.value ) } sx={ { flex: '0 1 240px' } } aria-label={ __( 'Add a language' ) } data-dk="lang-pick">
						<option value="">{ __( 'Add a language…' ) }</option>
						{ offer.map( ( c ) => <option key={ c[ 0 ] } value={ c[ 0 ] }>{ c[ 1 ] }</option> ) }
						<option value="_other">{ __( 'Another language…' ) }</option>
					</TextField>
					{ other && (
						<>
							<TextField size="small" label={ __( 'Name guests will see' ) } placeholder={ __( 'e.g. Română' ) } value={ name } onChange={ ( e ) => setName( e.target.value ) } sx={ { flex: '1 1 180px' } } />
							<TextField
								size="small"
								label={ __( 'Short code' ) }
								placeholder={ __( 'e.g. ro' ) }
								value={ code }
								onChange={ ( e ) => setCode( e.target.value ) }
								error={ !! code && ( ! validCode( cleanCode( code ) ) || used.includes( cleanCode( code ) ) ) }
								helperText={ __( 'Two or three letters, the way phones name the language (ro, pt-br). It is how a guest’s phone language is matched.' ) }
								sx={ { flex: '1 1 180px' } }
							/>
						</>
					) }
					<Button variant="contained" onClick={ add } disabled={ ! canAdd || busy } data-dk="lang-add">{ __( 'Add language' ) }</Button>
				</Stack>
			</Card>

			{ langs.length > 0 && (
				<Card sx={ { mb: 2 } }>
					<Typography sx={ { fontWeight: 650, fontSize: 15, mb: 1 } }>{ __( 'How guests and staff see it' ) }</Typography>
					<Row
						label={ __( 'Let guests choose a language' ) }
						hint={ guestCount
							? __( 'A small language picker appears on your menu, Order Online and Table QR pages. Switch this off to hide it everywhere without losing any translations.' )
							: __( 'Nothing shows yet: no language is switched on for guests above.' ) }
					>
						<Switch checked={ !! data.selector } disabled={ busy } onChange={ ( e ) => save( { selector: e.target.checked } ) } aria-label={ __( 'Let guests choose a language' ) } />
					</Row>
					<Row label={ __( 'What your own language is called' ) } hint={ __( 'The name guests see in the picker for the language your menu is written in.' ) }>
						<TextField
							size="small"
							fullWidth
							value={ sourceName }
							placeholder={ sprintf( __( 'e.g. Čeština (shown as “%s” until you fill this in)' ), data.sourceDefault || '' ) }
							onChange={ ( e ) => setSourceName( e.target.value ) }
							onBlur={ () => sourceName !== data.sourceName && save( { sourceName } ) }
							inputProps={ { 'data-dk': 'lang-source-name' } }
						/>
					</Row>
					<Row
						label={ __( 'When a guest first opens a page' ) }
						hint={ __( 'Either way, a guest’s own choice is remembered on their phone, and a link ending in ?dinekit_lang=de (a printed QR code, say) opens straight in that language.' ) }
					>
						<ToggleButtonGroup size="small" exclusive value={ data.first } onChange={ ( e, v ) => v && save( { first: v } ) }>
							<ToggleButton value="source">{ __( 'Start in my language' ) }</ToggleButton>
							<ToggleButton value="auto">{ __( 'Follow their phone’s language' ) }</ToggleButton>
						</ToggleButtonGroup>
					</Row>
					<Row
						label={ __( 'Language of the DineKit screens for your team' ) }
						hint={ __( 'For everyone who has not chosen their own. Each person can pick a language for their own screens from the top bar. Orders and kitchen tickets stay in your own language, and receipts follow the Receipt language below.' ) }
					>
						<TextField select size="small" fullWidth value={ data.staff || '' } onChange={ ( e ) => save( { staff: e.target.value }, () => toast.success( __( 'Saved. Reload the page to see it.' ) ) ) } aria-label={ __( 'Language of the DineKit screens for your team' ) }>
							<option value="">{ __( 'Your main wording (the Wording screen)' ) }</option>
							{ langs.map( ( l ) => <option key={ l.code } value={ l.code }>{ l.name }</option> ) }
						</TextField>
					</Row>
					<Row
						label={ __( 'Kitchen language' ) }
						hint={ __( 'For a kitchen team that reads another language than your menu. Dish names, sizes and options on the Kitchen Display and on kitchen tickets are shown in this language, using your menu translations. Anything not translated yet stays as you wrote it. Receipts, reports and what guests see are not affected.' ) }
					>
						<TextField select size="small" fullWidth value={ data.kitchen || '' } onChange={ ( e ) => save( { kitchen: e.target.value }, () => toast.success( __( 'Saved. The kitchen screen follows within a few seconds.' ) ) ) } aria-label={ __( 'Kitchen language' ) } data-dk="lang-kitchen">
							<option value="">{ __( 'As the menu is written' ) }</option>
							{ langs.map( ( l ) => <option key={ l.code } value={ l.code }>{ l.name }</option> ) }
						</TextField>
					</Row>
					<Row
						label={ __( 'Receipt language' ) }
						hint={ __( 'The language printed receipts come out in, whoever takes the payment. “The language the guest ordered in” matches the receipt they get by email; orders taken by your team print in your own language.' ) }
					>
						<TextField select size="small" fullWidth value={ data.receipt || '' } onChange={ ( e ) => save( { receipt: e.target.value }, () => toast.success( __( 'Saved. Reload the page to see it.' ) ) ) } aria-label={ __( 'Receipt language' ) } data-dk="lang-receipt">
							<option value="">{ __( 'Your own language' ) }</option>
							<option value="guest">{ __( 'The language the guest ordered in' ) }</option>
							{ langs.map( ( l ) => <option key={ l.code } value={ l.code }>{ l.name }</option> ) }
						</TextField>
					</Row>
					<Row
						label={ __( 'Translate in a spreadsheet' ) }
						hint={ __( 'Download every phrase with a column for each language, fill it in with Excel or Google Sheets, and import it back. Only cells you filled in are changed. Lines whose Original no longer matches your menu are skipped and listed, so text can never land on the wrong dish.' ) }
					>
						<Stack direction="row" spacing={ 1 } flexWrap="wrap" useFlexGap>
							<Button variant="outlined" onClick={ () => exportFile( 'menu' ) } data-dk="lang-export-menu">{ __( 'Download my menu' ) }</Button>
							<Button variant="outlined" onClick={ () => exportFile( 'all' ) }>{ __( 'Download everything' ) }</Button>
							<Button variant="outlined" disabled={ busy } onClick={ () => fileRef.current && fileRef.current.click() }>{ __( 'Import a spreadsheet' ) }</Button>
							<input ref={ fileRef } type="file" accept=".csv,text/csv" hidden data-dk="lang-import-file" onChange={ ( e ) => { importFile( e.target.files[ 0 ] ); e.target.value = ''; } } />
						</Stack>
					</Row>
					{ report && (
						<Alert severity={ report.skippedCount ? 'warning' : 'success' } sx={ { mt: 1 } } data-dk="lang-import-report" onClose={ () => setReport( null ) }>
							<Typography sx={ { fontSize: 13.5, fontWeight: 600 } }>
								{ sprintf(
									__( 'Imported: %s.' ),
									Object.keys( report.updated || {} ).map( ( c ) => sprintf( __( '%1$s — %2$d changed' ), ( langs.find( ( l ) => l.code === c ) || { name: c } ).name, report.updated[ c ] ) ).join( ', ' )
								) }
								{ report.skippedCount > 0 && ' ' + sprintf( __( '%d line(s) were skipped:' ), report.skippedCount ) }
							</Typography>
							{ ( report.skipped || [] ).slice( 0, 8 ).map( ( s ) => (
								<Typography key={ s.line + s.ref } sx={ { fontSize: 12.5 } }>{ sprintf( __( 'Line %1$d: %2$s' ), s.line, s.why ) }</Typography>
							) ) }
							{ ( report.unknown || [] ).length > 0 && (
								<Typography sx={ { fontSize: 12.5 } }>{ sprintf( __( 'The file also had a column for %s, which is not one of your languages, so it was left out.' ), report.unknown.join( ', ' ) ) }</Typography>
							) }
						</Alert>
					) }
				</Card>
			) }

			{ current && (
				<Card>
					<Stack direction="row" spacing={ 2 } alignItems="center" flexWrap="wrap" useFlexGap sx={ { mb: 2 } }>
						<Typography sx={ { fontWeight: 650, fontSize: 15, flex: '1 1 200px' } }>{ sprintf( __( 'Translate into %s' ), current.name ) }</Typography>
						{ langs.length > 1 && (
							<TextField select size="small" value={ active } onChange={ ( e ) => setActive( e.target.value ) } aria-label={ __( 'Language to translate' ) }>
								{ langs.map( ( l ) => <option key={ l.code } value={ l.code }>{ l.name }</option> ) }
							</TextField>
						) }
						<ToggleButtonGroup size="small" exclusive value={ tab } onChange={ ( e, v ) => v && setTab( v ) }>
							<ToggleButton value="menu" data-dk="lang-tab-menu">{ __( 'Your menu' ) }</ToggleButton>
							<ToggleButton value="text" data-dk="lang-tab-text">{ __( 'DineKit’s own text' ) }</ToggleButton>
						</ToggleButtonGroup>
					</Stack>
					{ 'menu' === tab
						? <LanguageMenuText key={ current.code } lang={ current } kinds={ data.kinds } hasKey={ !! ( data.ai && data.ai.hasKey ) } navigate={ navigate } onProgress={ refresh } />
						: <LanguageOwnText key={ current.code } lang={ current } hasKey={ !! ( data.ai && data.ai.hasKey ) } navigate={ navigate } onProgress={ refresh } /> }
				</Card>
			) }

			<ConfirmDialog
				open={ !! removing }
				title={ removing ? sprintf( __( 'Remove %s?' ), removing.name ) : '' }
				message={ __( 'Its translations of your menu and of DineKit’s text are deleted with it. Download a spreadsheet first if you might want them back. Your menu itself is not touched.' ) }
				confirmLabel={ __( 'Remove language' ) }
				cancelLabel={ __( 'Keep it' ) }
				busy={ busy }
				onCancel={ () => setRemoving( null ) }
				onConfirm={ () => save( { languages: langs.filter( ( l ) => l.code !== removing.code ) }, () => setRemoving( null ) ) }
			/>
		</Page>
	);
}
