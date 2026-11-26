import React, { useRef, useState } from 'react';
import { Box, Typography } from '../ui';
import { tokens } from '../theme';
import { dims, planBounds, fitScale, ROOM_W, ROOM_H, FIT_HEIGHT, MIN_SCALE, MAX_SCALE } from '../lib/floor';
import useElementSize from '../lib/useElementSize';

// Read-only, responsive renderer for a set of positioned tables — the same
// geometry and tile look as the Floor Plan editor (rotating tile with a
// counter-rotated upright label + orientation pip), but presentational only.
// The caller supplies per-table visual state via `render(table)` and taps via
// `onTile(table)`.
//
// Scaling rules, learned the hard way:
//  - Fit BOTH axes. Fitting width alone clipped every plan deeper than it was wide.
//  - When the fit floor is reached, SCROLL rather than clip. Clipped tables were
//    not merely off-screen, they were untappable.
//  - Counter-scale the label so it holds a constant on-screen size. At the old
//    0.4 floor a 12.5px label rendered at 5px, which is what "hard to know what's
//    what and where" actually meant.

// Labels hold this on-screen px size no matter how far the plan is scaled down.
const LABEL_PX = 11;
const SUB_PX = 9.5;
// Below this scale a tile is too small to carry two lines; drop the sub line.
const SUB_MIN_SCALE = 0.55;
// Press-and-hold to peek at a tile's detail. Touch devices never see `title`.
const PEEK_MS = 450;

export default function FloorCanvas( {
	tables,
	render,
	onTile,
	minScale = MIN_SCALE,
	maxScale = MAX_SCALE,
	// Defaults deliberately match the editor's. Take Order and Floor Plan are the
	// same room; if these drift, the same table renders at two different sizes.
	minW = ROOM_W,
	minH = ROOM_H,
	height = FIT_HEIGHT,
} ) {
	const wrapRef = useRef( null );
	const { width, height: boxH } = useElementSize( wrapRef );
	const [ peek, setPeek ] = useState( null ); // table id whose detail is showing
	const hold = useRef( null );
	const held = useRef( false );

	const bounds = planBounds( tables, minW, minH );
	// Measured height, not a constant — a fixed number here is what made the floor
	// 520px tall on Take Order while the editor gave it 720.
	const scale = width ? fitScale( width, boxH, bounds.w, bounds.h, { min: minScale, max: maxScale } ) : 1;

	// Design-space font sizes chosen so the rendered result is a constant px.
	const labelFont = LABEL_PX / scale;
	const subFont = SUB_PX / scale;

	const startHold = ( t, st ) => {
		held.current = false;
		clearTimeout( hold.current );
		hold.current = setTimeout( () => {
			held.current = true;
			setPeek( ( cur ) => ( cur === t.id ? null : t.id ) );
		}, PEEK_MS );
		return st;
	};
	const endHold = () => clearTimeout( hold.current );

	return (
		<Box
			ref={ wrapRef }
			sx={ {
				position: 'relative',
				width: '100%',
				height,
				// Scroll, never clip — at the fit floor the plan is still fully reachable.
				overflow: 'auto',
				WebkitOverflowScrolling: 'touch',
				// Chrome lives on the MEASURED box, exactly as it does in FloorPlan. Put
				// the border on the inner layer instead and the two boxes measure 2px
				// apart, which is enough to split the shared scale.
				borderRadius: '12px',
				border: `1px solid ${ tokens.border }`,
				boxShadow: 'inset 0 1px 3px rgba(24,24,27,.03)',
				bgcolor: '#fbfbfd',
			} }
		>
			{ /* wording-ignore-next-line */ }
			<style>{ '@keyframes dkCheckPulse{0%,100%{box-shadow:0 0 0 0 rgba(220,38,38,.55)}50%{box-shadow:0 0 0 9px rgba(220,38,38,0)}}' }</style>
			{ /* Outer box reserves the SCALED footprint so the page lays out correctly;
			     the inner box keeps natural design-space coordinates. This replaces the
			     old negative-margin compensation hack. */ }
			<Box sx={ { width: bounds.w * scale, height: bounds.h * scale, position: 'relative' } }>
				<Box
					sx={ {
						position: 'absolute',
						top: 0,
						left: 0,
						width: bounds.w,
						height: bounds.h,
						transform: `scale(${ scale })`,
						transformOrigin: 'top left',
						backgroundImage: `radial-gradient(${ tokens.border2 } 1px, transparent 1px)`,
						backgroundSize: '22px 22px',
						backgroundPosition: '11px 11px',
					} }
				>
					{ ( tables || [] ).map( ( t ) => {
						const d = dims( t.shape );
						const st = ( render && render( t ) ) || {};
						const rot = t.rotation || 0;
						const isPeek = peek === t.id;
						return (
							<Box
								key={ t.id }
								onPointerDown={ () => startHold( t, st ) }
								onPointerUp={ endHold }
								onPointerCancel={ endHold }
								onPointerLeave={ endHold }
								onClick={ () => {
									// A press-and-hold peek must not also open the table.
									if ( held.current ) {
										held.current = false;
										return;
									}
									if ( ! st.disabled && onTile ) {
										onTile( t );
									}
								} }
								title={ st.title || t.name }
								aria-label={ st.title || t.name }
								sx={ {
									position: 'absolute',
									left: t.x || 0,
									top: t.y || 0,
									width: d.w,
									height: d.h,
									transform: `rotate(${ rot }deg)`,
									borderRadius: d.radius,
									background: st.bg || tokens.surface,
									border: `${ st.dashed ? '2px dashed' : '2px solid' } ${ st.border || tokens.border2 }`, // wording-ignore
									opacity: st.dim ? 0.62 : 1,
									boxShadow: st.raised ? tokens.shadowSm : 'none',
									display: 'flex',
									alignItems: 'center',
									justifyContent: 'center',
									cursor: st.disabled ? 'not-allowed' : 'pointer',
									userSelect: 'none',
									touchAction: 'manipulation',
									transition: 'box-shadow .15s ease, transform .08s ease',
									animation: st.pulse ? 'dkCheckPulse 1.15s ease-in-out infinite' : 'none', // wording-ignore
									'&:hover': st.disabled ? {} : { boxShadow: tokens.shadowMd },
								} }
							>
								{ /* Orientation pip — rotates WITH the table so you can tell facing. */ }
								<Box aria-hidden="true" sx={ { position: 'absolute', top: 4, left: '50%', transform: 'translateX(-50%)', width: 16, height: 4, borderRadius: 2, bgcolor: st.fg || tokens.muted2, opacity: 0.55 } } />
								{ /* Label counter-rotated so it always reads upright, and counter-scaled
								     so it holds a constant on-screen size however far the plan is zoomed out. */ }
								<Box sx={ { transform: `rotate(${ -rot }deg)`, textAlign: 'center', lineHeight: 1.05, whiteSpace: 'nowrap' } }>
									<Typography sx={ { fontSize: labelFont, fontWeight: 700, color: st.fg || tokens.ink } }>{ t.name }</Typography>
									{ st.sub != null && scale >= SUB_MIN_SCALE && (
										<Typography sx={ { fontSize: subFont, fontWeight: 600, color: st.fg || tokens.muted, fontVariantNumeric: 'tabular-nums', mt: 0.15 } }>{ st.sub }</Typography>
									) }
								</Box>
								{ /* Press-and-hold detail. The status reason (who's seated, party size,
								     why this tile is amber or red) used to live only in `title`, which
								     no touch device can show. */ }
								{ isPeek && (
									<Box
										onClick={ ( e ) => { e.stopPropagation(); setPeek( null ); } }
										sx={ {
											position: 'absolute',
											bottom: `calc(100% + ${ 6 / scale }px)`,
											left: '50%',
											transform: `translateX(-50%) rotate(${ -rot }deg)`,
											zIndex: 5,
											px: `${ 8 / scale }px`,
											py: `${ 5 / scale }px`,
											borderRadius: `${ 8 / scale }px`,
											bgcolor: tokens.ink,
											color: '#fff',
											fontSize: LABEL_PX / scale,
											fontWeight: 600,
											lineHeight: 1.35,
											whiteSpace: 'normal',
											width: `${ 190 / scale }px`,
											textAlign: 'center',
											boxShadow: tokens.shadowMd,
										} }
									>
										{ st.title || t.name }
									</Box>
								) }
							</Box>
						);
					} ) }
				</Box>
			</Box>
		</Box>
	);
}
