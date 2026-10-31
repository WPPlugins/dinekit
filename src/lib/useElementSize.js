import { useEffect, useLayoutEffect, useRef, useState } from 'react';

// Measure an element's content box and keep it current. Used by anything that
// scales a fixed design space to fit the screen (the floor plan editor and the
// read-only floor canvas), which is why it reports BOTH axes — the floor used
// to fit width only and silently clipped every plan deeper than it was wide.
//
// The layout effect deliberately has NO dependency array. These views render a
// loading skeleton first, so on mount `ref.current` is null; with `[ref]` deps
// the effect would capture that null, never re-run (the ref object identity
// never changes) and the observer would never attach — the plan then sits at
// scale 1 forever and clips exactly as it did before. Running every render and
// bailing when the node is unchanged is cheap and correct.
//
// Returns { width: 0, height: 0 } until first measurement; callers should treat
// 0 as "not measured yet" and fall back to scale 1.
export default function useElementSize( ref ) {
	const [ size, setSize ] = useState( { width: 0, height: 0 } );
	const observed = useRef( null );
	const observer = useRef( null );

	useLayoutEffect( () => {
		const el = ref.current;
		if ( el === observed.current ) {
			return;
		}
		if ( observer.current ) {
			observer.current.disconnect();
			observer.current = null;
		}
		observed.current = el;
		if ( ! el ) {
			return;
		}
		const measure = () => {
			// Round down: a fractional width can round the scaled content up past
			// the container and produce a permanent 1px scrollbar.
			const w = Math.floor( el.clientWidth );
			const h = Math.floor( el.clientHeight );
			setSize( ( prev ) => ( prev.width === w && prev.height === h ? prev : { width: w, height: h } ) );
		};
		measure();
		if ( typeof ResizeObserver !== 'undefined' ) {
			observer.current = new ResizeObserver( measure );
			observer.current.observe( el );
		}
	} );

	// Fallback for the no-ResizeObserver case, plus teardown on unmount.
	useEffect( () => {
		const onResize = () => {
			const el = observed.current;
			if ( ! el || typeof ResizeObserver !== 'undefined' ) {
				return;
			}
			setSize( { width: Math.floor( el.clientWidth ), height: Math.floor( el.clientHeight ) } );
		};
		window.addEventListener( 'resize', onResize );
		return () => {
			window.removeEventListener( 'resize', onResize );
			if ( observer.current ) {
				observer.current.disconnect();
				observer.current = null;
			}
		};
	}, [] );

	return size;
}
