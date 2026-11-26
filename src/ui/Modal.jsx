import React, { useEffect } from 'react';
import Portal from './Portal';
import { sxResolve, cx } from './sx';

// Open modals, oldest first. Escape closes only the top one, so a sheet opened
// from inside another (dish options over New order, a confirm over the bill)
// never takes its parent — and the staff member's work — down with it.
const openStack = [];

// A centered dialog popup — backdrop + card, portalled above everything (incl.
// drawers/menus). Closes on Escape and backdrop click. The child provides its
// own content/chrome; pass sx to size the panel.
const Modal = React.forwardRef( function Modal(
	{ open, onClose, children, closeOnBackdrop = true, sx, className, ...rest },
	ref
) {
	// See Drawer: call sites pass inline arrows, so keep onClose in a ref rather
	// than re-running this effect on every parent render.
	const onCloseRef = React.useRef( onClose );
	onCloseRef.current = onClose;

	useEffect( () => {
		if ( ! open ) {
			return;
		}
		const token = {};
		openStack.push( token );
		const onKey = ( e ) => {
			if ( e.key === 'Escape' && onCloseRef.current && openStack[ openStack.length - 1 ] === token ) {
				onCloseRef.current( e, 'escapeKeyDown' );
			}
		};
		document.addEventListener( 'keydown', onKey );
		return () => {
			document.removeEventListener( 'keydown', onKey );
			const i = openStack.indexOf( token );
			if ( i > -1 ) {
				openStack.splice( i, 1 );
			}
		};
	}, [ open ] );

	if ( ! open ) {
		return null;
	}
	const r = sxResolve( sx );
	return (
		<Portal>
			<div className="dk-modal">
				<div
					className="dk-modal__backdrop"
					onClick={ closeOnBackdrop ? ( e ) => onClose && onClose( e, 'backdropClick' ) : undefined }
				/>
				<div
					ref={ ref }
					role="dialog"
					aria-modal="true"
					className={ cx( 'dk-modal__panel', className, r.className ) }
					style={ r.style }
					{ ...rest }
				>
					{ children }
				</div>
			</div>
		</Portal>
	);
} );

export default Modal;
