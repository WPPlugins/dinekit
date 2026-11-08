// Shared helpers for the wording scripts: find the admin sources, parse JSX.
import fs from 'fs';
import path from 'path';
import { parse as babelParse } from '@babel/parser';

export function* walkSources( dir ) {
	for ( const e of fs.readdirSync( dir, { withFileTypes: true } ) ) {
		const p = path.join( dir, e.name );
		if ( e.isDirectory() ) {
			yield* walkSources( p );
		} else if ( /\.(jsx?|mjs)$/.test( e.name ) ) {
			yield p;
		}
	}
}

export function parse( code, file ) {
	try {
		return babelParse( code, { sourceType: 'module', plugins: [ 'jsx' ], errorRecovery: true } );
	} catch ( e ) {
		throw new Error( `${ file }: ${ e.message }` );
	}
}

// Depth-first walk; cb( node, parent, key ).
export function visit( node, cb, parent = null, key = null ) {
	if ( ! node || 'object' !== typeof node ) {
		return;
	}
	if ( Array.isArray( node ) ) {
		node.forEach( ( n ) => visit( n, cb, parent, key ) );
		return;
	}
	if ( 'string' !== typeof node.type ) {
		return;
	}
	cb( node, parent, key );
	for ( const k of Object.keys( node ) ) {
		if ( 'loc' === k || 'start' === k || 'end' === k || 'leadingComments' === k || 'trailingComments' === k ) {
			continue;
		}
		const v = node[ k ];
		if ( v && 'object' === typeof v ) {
			visit( v, cb, node, k );
		}
	}
}
