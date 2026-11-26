// Shared floor-plan geometry — the single source of truth for table footprints,
// the design space and the fit maths, imported by BOTH the Floor Plan editor
// (FloorPlan.jsx) and the read-only live floor (FloorCanvas.jsx / Take Order)
// so the two can never drift apart.
//
// THE IMPORTANT IDEA: x/y are DESIGN-SPACE coordinates, not screen pixels.
// They used to be both at once — the editor clamped drags to the live DOM width
// (`rect.width - w`), so the legal coordinate space was whatever browser window
// you happened to author on, and a plan laid out on a big monitor had tables
// that literally could not exist on a tablet. Everything here exists to keep
// the model in design space and let each view scale that space to fit itself.

import { __ } from './i18n';

// The design space. Tables may be placed anywhere inside this; it is deliberately
// larger than any screen so a real venue layout fits. Nothing existing can fall
// outside it — the old clamp could never produce x > 1120 or y > 720.
export const CANVAS_W = 1600;
export const CANVAS_H = 1200;

// The default working area a room starts at, before any table is pushed past it.
// Matches the historic canvas (the old 1120 content width × the old CANVAS_H) so existing
// plans open looking exactly as they did.
export const ROOM_W = 1120;
export const ROOM_H = 720;

// Auto-placement grid — must match the wizard's seeding in includes/rest.php.
export const GRID_COLS = 8;
export const GRID_GAP = 90;

// Drag snap, in design-space units.
export const SNAP = 10;
export const snap = ( v ) => Math.round( v / SNAP ) * SNAP;

// Breathing room around the tables when fitting a plan to its container.
export const PAD = 28;

// Height of the box a plan is fitted into, as a CSS expression. BOTH the editor
// and the read-only floor use this, because the plan must be the same size on
// Floor Plan and on Take Order — it is the same room. Grows with a tall screen,
// floors so it never becomes a slot, caps so it stays sane on a 4K panel.
export const FIT_HEIGHT = 'clamp(420px, 72vh, 1000px)';

// Scale clamp, shared for the same reason. Above 1 a small plan is allowed to
// grow into a big screen instead of marooning itself in the top-left corner.
export const MIN_SCALE = 0.3;
export const MAX_SCALE = 1.3;

// Bounds grow in steps so that dragging a table outward nudges the scale in
// visible increments instead of shrinking the whole plan continuously under
// the cursor, which reads as the floor sliding away while you drag.
const STEP = 100;

// Table shapes and their pixel footprint. Radius MUST be a string with units —
// a bare number is scaled by theme.shape.borderRadius (×8) and clamps every
// shape into a circle. '50%' = round; px strings keep square/rect/bar squared.
export const SHAPES = {
	round: { w: 62, h: 62, radius: '50%', label: __( 'Round' ) },
	square: { w: 62, h: 62, radius: '10px', label: __( 'Square' ) },
	rect: { w: 104, h: 62, radius: '10px', label: __( 'Rectangle' ) },
	bar: { w: 150, h: 42, radius: '10px', label: __( 'Bar / bench' ) },
};

export const dims = ( shape ) => SHAPES[ shape ] || SHAPES.round;

// Axis-aligned bounding box of a w×h box rotated by `deg` degrees. A rotated
// bar (150×42) occupies a very different footprint from its unrotated dims, so
// both the fit bounds and the drag clamp have to go through this.
export function bbox( w, h, deg ) {
	const r = ( ( deg || 0 ) * Math.PI ) / 180;
	const c = Math.abs( Math.cos( r ) );
	const s = Math.abs( Math.sin( r ) );
	return { w: w * c + h * s, h: w * s + h * c };
}

// The rotated footprint of a table, and how far it reaches from its origin.
export function footprint( table ) {
	const d = dims( table.shape );
	return bbox( d.w, d.h, table.rotation );
}

// The area a set of tables actually occupies, in design-space units — used to
// decide what to fit. Floors at (minW, minH) so a two-table room doesn't render
// enormous, rounds up to STEP so the scale doesn't jitter mid-drag, and caps at
// the design space.
export function planBounds( tables, minW = ROOM_W, minH = ROOM_H ) {
	let w = 0;
	let h = 0;
	( tables || [] ).forEach( ( t ) => {
		const b = footprint( t );
		w = Math.max( w, ( t.x || 0 ) + b.w );
		h = Math.max( h, ( t.y || 0 ) + b.h );
	} );
	w = Math.ceil( ( w + PAD ) / STEP ) * STEP;
	h = Math.ceil( ( h + PAD ) / STEP ) * STEP;
	return {
		w: Math.min( CANVAS_W, Math.max( minW, w ) ),
		h: Math.min( CANVAS_H, Math.max( minH, h ) ),
	};
}

// Scale that fits contentW×contentH inside boxW×boxH. Fits BOTH axes — fitting
// width alone (what FloorCanvas used to do) silently clipped every plan that was
// deeper than it was wide. A zero/unknown box measures as "not yet laid out",
// so callers get 1 and re-render once the ResizeObserver reports real numbers.
export function fitScale( boxW, boxH, contentW, contentH, opts = {} ) {
	const { min = 0.25, max = 1 } = opts;
	if ( ! boxW || ! contentW ) {
		return 1;
	}
	const byW = boxW / contentW;
	const byH = boxH ? boxH / contentH : byW;
	return Math.max( min, Math.min( max, Math.min( byW, byH ) ) );
}

// Clamp a table's origin so its ROTATED footprint stays inside the design space.
// The editor used to clamp with unrotated dims, so a rotated bar clamped against
// the wrong axis and could be dragged part-way out of the plan.
export function clampToSpace( x, y, table ) {
	const b = footprint( table );
	return {
		x: Math.max( 0, Math.min( CANVAS_W - b.w, x ) ),
		y: Math.max( 0, Math.min( CANVAS_H - b.h, y ) ),
	};
}
