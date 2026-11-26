/**
 * Collect every admin-app phrase passed to __() / _n() into dist/wording.json,
 * so the Wording screen can list them all. Runs after `vite build`.
 */
import fs from 'fs';
import path from 'path';
import { fileURLToPath } from 'url';
import { walkSources, parse, visit } from './wording-ast.js';

const root = path.resolve( path.dirname( fileURLToPath( import.meta.url ) ), '..' );
const found = new Set();

for ( const file of walkSources( path.join( root, 'src' ) ) ) {
	const ast = parse( fs.readFileSync( file, 'utf8' ), file );
	visit( ast, ( node ) => {
		if ( 'CallExpression' !== node.type || 'Identifier' !== node.callee.type ) {
			return;
		}
		const name = node.callee.name;
		const take = '__' === name ? 1 : ( '_n' === name ? 2 : 0 );
		for ( let i = 0; i < take; i++ ) {
			const a = node.arguments[ i ];
			if ( a && 'StringLiteral' === a.type && a.value.trim() ) {
				found.add( a.value );
			}
		}
	} );
}

const out = path.join( root, 'dist', 'wording.json' );
fs.mkdirSync( path.dirname( out ), { recursive: true } );
fs.writeFileSync( out, JSON.stringify( [ ...found ].sort() ) );
console.log( `wording: ${ found.size } admin phrases → dist/wording.json` );
