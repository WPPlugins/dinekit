import React, { useState } from 'react';
import { Modal, Box, Stack, Typography, Button, TextField, IconButton, Tooltip, CircularProgress } from '../../ui';
import AddPhotoAlternateOutlinedIcon from '@mui/icons-material/AddPhotoAlternateOutlined';
import DeleteOutlineIcon from '@mui/icons-material/DeleteOutline';
import { openMediaPicker } from '../../lib/media';
import { useToast } from '../Toast';
import { tokens } from '../../theme';
import { __, sprintf } from '../../lib/i18n';

/**
 * Photo, video and colour for one menu section. The photo and video show under
 * the section's heading on the public menu; the photo's description can be
 * shown as a caption; the colour is worn by the heading on the menu and the
 * order page. The photo comes from the media library; the video is a
 * YouTube/Vimeo link or a video file uploaded to the media library.
 */
const SWATCHES = [ '#b45309', '#b91c1c', '#15803d', '#0e7490', '#1d4ed8', '#6d28d9', '#be185d', '#475569' ];

// A CSS border of the given width and colour (not words anyone reads).
const ring = ( w, c ) => `${ w }px solid ${ c }`; // wording-ignore

export default function SectionMediaDialog( { section, busy, onSave, onClose } ) {
	const toast = useToast();
	const [ image, setImage ] = useState( section.image || null );
	const [ video, setVideo ] = useState( section.video || '' );
	const [ caption, setCaption ] = useState( !! section.caption );
	const [ color, setColor ] = useState( section.color || '' );

	const pickImage = () => {
		openMediaPicker(
			( att ) => setImage( {
				id: att.id,
				thumb: att.sizes?.thumbnail?.url || att.url,
				url: att.url,
				alt: att.alt || '',
			} ),
			( message ) => toast.error( __( 'Media library unavailable' ), message )
		);
	};

	return (
		<Modal open onClose={ busy ? undefined : onClose } sx={ { maxWidth: 480 } }>
			<Box sx={ { p: 3 } }>
				<Typography sx={ { fontSize: 16, fontWeight: 650, color: tokens.ink, mb: 0.5 } }>
					{ sprintf( __( 'Photo, video & colour — %s' ), section.name ) }
				</Typography>
				<Typography sx={ { fontSize: 13.5, color: tokens.muted, lineHeight: 1.5, mb: 2 } }>
					{ sprintf( __( 'These appear under the “%s” heading on your public menu — a banner photo, a short video, or both.' ), section.name ) }
				</Typography>

				<Typography className="dinekit-microlabel" sx={ { fontSize: 12, fontWeight: 700, color: tokens.muted2, mb: 0.75 } }>
					{ __( 'Section photo' ) }
				</Typography>
				<Stack direction="row" spacing={ 1.5 } alignItems="center" sx={ { mb: image ? 1 : 2.25 } }>
					{ image ? (
						<>
							<Box
								component="img"
								src={ image.thumb || image.url }
								alt=""
								sx={ { width: 72, height: 54, objectFit: 'cover', borderRadius: '8px', border: `1px solid ${ tokens.border }` } }
							/>
							<Button size="small" variant="outlined" onClick={ pickImage }>{ __( 'Change photo' ) }</Button>
							<Tooltip title={ __( 'Remove photo' ) }>
								<IconButton size="small" onClick={ () => setImage( null ) } sx={ { color: tokens.muted } }>
									<DeleteOutlineIcon fontSize="small" />
								</IconButton>
							</Tooltip>
						</>
					) : (
						<Button size="small" variant="outlined" startIcon={ <AddPhotoAlternateOutlinedIcon /> } onClick={ pickImage }>
							{ __( 'Add photo' ) }
						</Button>
					) }
				</Stack>

				{ image && (
					<Box sx={ { mb: 2.25 } }>
						<Box component="label" sx={ { display: 'flex', alignItems: 'center', gap: 1, fontSize: 13.5, color: tokens.ink, cursor: 'pointer' } }>
							<Box component="input" type="checkbox" checked={ caption } onChange={ ( e ) => setCaption( e.target.checked ) } data-dk="section-caption" />
							{ __( 'Show the photo’s description under it as a caption' ) }
						</Box>
						{ caption && (
							<Typography sx={ { fontSize: 12, color: tokens.muted2, mt: 0.5, ml: 3 } } data-dk="section-caption-note">
								{ image.alt
									? sprintf( __( 'Caption: “%s”' ), image.alt )
									: __( 'This photo has no description yet. Add one in your media library, in the box called Alternative Text, and it will appear here.' ) }
							</Typography>
						) }
					</Box>
				) }

				<Typography className="dinekit-microlabel" sx={ { fontSize: 12, fontWeight: 700, color: tokens.muted2, mb: 0.75 } }>
					{ __( 'Section colour' ) }
				</Typography>
				<Stack direction="row" spacing={ 0.75 } alignItems="center" flexWrap="wrap" useFlexGap sx={ { mb: 0.75 } } data-dk="section-colours">
					<Tooltip title={ __( 'No colour of its own' ) }>
						<Box component="button" type="button" onClick={ () => setColor( '' ) } aria-label={ __( 'No colour of its own' ) } aria-pressed={ '' === color } data-dk="section-colour-none"
							sx={ { width: 26, height: 26, borderRadius: '50%', cursor: 'pointer', p: 0, bgcolor: '#fff', border: '' === color ? ring( 2, tokens.ink ) : ring( 1, tokens.border ), backgroundImage: 'linear-gradient(135deg, transparent 46%, #d4d4d8 46%, #d4d4d8 54%, transparent 54%)' } } />
					</Tooltip>
					{ SWATCHES.map( ( sw ) => (
						<Box key={ sw } component="button" type="button" onClick={ () => setColor( sw ) } aria-label={ sw } aria-pressed={ color.toLowerCase() === sw } data-dk-colour={ sw }
							sx={ { width: 26, height: 26, borderRadius: '50%', cursor: 'pointer', p: 0, bgcolor: sw, border: ring( 2, color.toLowerCase() === sw ? tokens.ink : '#fff' ), boxShadow: `0 0 0 1px ${ tokens.border }` } } />
					) ) }
					<Box component="input" type="color" value={ /^#[0-9a-f]{6}$/i.test( color ) ? color : '#4f46e5' } onChange={ ( e ) => setColor( e.target.value ) } aria-label={ __( 'Pick another colour' ) } title={ __( 'Pick another colour' ) }
						sx={ { width: 30, height: 30, p: 0, border: 0, bgcolor: 'transparent', cursor: 'pointer' } } />
				</Stack>
				<Typography sx={ { fontSize: 12, color: tokens.muted2, mb: 2.25 } }>
					{ __( 'Gives this section’s heading its own colour on your menu and your order page, so sections stand apart. Leave it without a colour to follow your menu’s main colour.' ) }
				</Typography>

				<Typography className="dinekit-microlabel" sx={ { fontSize: 12, fontWeight: 700, color: tokens.muted2, mb: 0.75 } }>
					{ __( 'Section video' ) }
				</Typography>
				<TextField
					value={ video }
					onChange={ ( e ) => setVideo( e.target.value ) }
					placeholder={ __( 'Paste a YouTube or Vimeo link…' ) }
					size="small"
					fullWidth
				/>
				<Typography sx={ { fontSize: 12, color: tokens.muted2, mt: 0.75 } }>
					{ __( 'YouTube and Vimeo links work, or upload a video to your media library and paste its file link. Leave blank for no video.' ) }
				</Typography>

				<Stack direction="row" spacing={ 1 } justifyContent="flex-end" sx={ { mt: 2.5 } }>
					<Button variant="text" onClick={ onClose } disabled={ busy } sx={ { color: tokens.muted } }>
						{ __( 'Cancel' ) }
					</Button>
					<Button
						variant="contained"
						onClick={ () => onSave( { image: image ? image.id : 0, video: video.trim(), caption: !! ( image && caption ), color } ) }
						disabled={ busy }
						startIcon={ busy ? <CircularProgress size={ 15 } color="inherit" /> : null }
					>
						{ __( 'Save' ) }
					</Button>
				</Stack>
			</Box>
		</Modal>
	);
}
