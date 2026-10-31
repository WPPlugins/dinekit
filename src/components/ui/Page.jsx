import React from 'react';
import { Box } from '../../ui';
import { FRAME_WIDTH } from '../../theme';

// The single content column — ONE fluid, centred frame, used by every screen.
//
// History, so nobody reinvents the problem: this used to take a `width` prop and
// the app ended up with five competing values (860 / 900 / 1120 / 1600 / '100%')
// plus two views that rolled their own. Because the column was centred, differing
// widths moved the left edge ~130px between screens and the whole UI twitched on
// navigation. Left-aligning the column killed the twitch but looked wrong — all
// the dead space piled up on the right, on a 1920 monitor 42% of the screen.
//
// The fix is not an alignment trick, it's removing the variation: every page now
// gets the same fluid frame, so it is centred AND stable. A page that shouldn't
// stretch (a form, a reading column) constrains its own content BLOCK instead —
// the page header still spans the frame, so headings line up everywhere.
//
// Grows to fill the screen up to FRAME_WIDTH; below that it is simply 100%.
export default function Page( { children } ) {
	return (
		<Box sx={ { maxWidth: FRAME_WIDTH, mx: 'auto', width: '100%', minWidth: 0 } }>
			{ children }
		</Box>
	);
}
