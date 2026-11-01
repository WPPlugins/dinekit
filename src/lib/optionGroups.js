// Shared customization groups: a dish's `modifierSource` mixes its own groups
// with { ref: 'og_...' } entries. Resolving swaps each ref for the live shared
// group (same shape the server sends as `modifiers`), dropping deleted ones.
export function resolveModifiers( source, groups ) {
	const byId = {};
	( groups || [] ).forEach( ( g ) => {
		byId[ g.id ] = g;
	} );
	const out = [];
	( source || [] ).forEach( ( entry ) => {
		if ( entry && entry.ref ) {
			const g = byId[ entry.ref ];
			if ( g ) {
				const { id, ...rest } = g;
				out.push( { ...rest, shared: id } );
			}
			return;
		}
		out.push( entry );
	} );
	return out;
}

// The editable list for a dish: its raw source, falling back to the resolved
// list for data loaded before shared groups existed.
export function sourceOf( item ) {
	return item.modifierSource || item.modifiers || [];
}

// How many (non-archived) dishes reference a shared group.
export function usageCount( items, id ) {
	return ( items || [] ).filter( ( it ) => sourceOf( it ).some( ( e ) => e && e.ref === id ) ).length;
}

// A blank own group, as "Add" creates it in the dish editor.
export const blankGroup = () => ( { name: '', type: 'choose', min: 1, max: 1, options: [ { label: '', price: '' } ] } );
