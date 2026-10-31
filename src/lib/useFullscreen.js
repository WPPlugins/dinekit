import { useEffect, useState } from 'react';

// Fullscreen a single element. Extracted from KitchenView, which was the only
// place in the app that did this, because it is the only mechanism that reclaims
// the WordPress chrome — the admin menu (160px), the adminbar (32px) and the app
// shell padding (64px) together take ~256px of width, which is what pushes an
// iPad in portrait down to ~668px of usable content.
//
// Returns [ isFull, toggle, supported ].
export default function useFullscreen( ref ) {
	const [ isFull, setIsFull ] = useState( false );

	useEffect( () => {
		const onChange = () => setIsFull( !! document.fullscreenElement );
		document.addEventListener( 'fullscreenchange', onChange );
		return () => document.removeEventListener( 'fullscreenchange', onChange );
	}, [] );

	const toggle = () => {
		if ( document.fullscreenElement ) {
			if ( document.exitFullscreen ) {
				document.exitFullscreen();
			}
		} else if ( ref.current && ref.current.requestFullscreen ) {
			// Fullscreen just this element — a floor tablet wants the plan, not wp-admin.
			ref.current.requestFullscreen().catch( () => {} );
		}
	};

	const supported =
		typeof document !== 'undefined' &&
		!! ( document.fullscreenEnabled && document.documentElement.requestFullscreen );

	return [ isFull, toggle, supported ];
}
