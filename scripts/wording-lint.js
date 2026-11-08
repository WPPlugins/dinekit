/**
 * Find admin text that is NOT going through __(), so it can't be reworded.
 *
 *   node scripts/wording-lint.js            per-file counts (worst first)
 *   node scripts/wording-lint.js src/x.jsx  every finding in those files
 *   node scripts/wording-lint.js --check    exit 1 if anything is left
 *
 * Heuristic, tuned to this codebase. A line ending in `// wording-ignore`
 * (or the line after a `// wording-ignore-next-line`) is skipped — use it for
 * text that is genuinely not user-facing (CSS values, keys, codes, brand names).
 */
import fs from 'fs';
import path from 'path';
import { fileURLToPath } from 'url';
import { walkSources, parse, visit } from './wording-ast.js';

const root = path.resolve( path.dirname( fileURLToPath( import.meta.url ) ), '..' );

// JSX attributes that carry words a person reads.
const TEXT_ATTRS = new Set( [
	'label', 'title', 'subtitle', 'placeholder', 'helperText', 'description', 'aria-label', 'alt',
	'tooltip', 'hint', 'emptyText', 'primary', 'secondary', 'text', 'message', 'confirmLabel',
	'cancelLabel', 'heading', 'action', 'button', 'verb', 'caption', 'body', 'action', 'cta', 'note', 'empty', 'sub', 'detail',
] );
// Object keys whose string values are words a person reads.
const TEXT_KEYS = new Set( [
	'label', 'title', 'subtitle', 'hint', 'help', 'description', 'desc', 'placeholder', 'text',
	'message', 'msg', 'heading', 'caption', 'tip', 'body', 'empty', 'sub', 'detail', 'short',
	'long', 'cta', 'action', 'button', 'verb', 'name', 'group', 'confirm', 'note', 'error', 'what', 'why',
] );
// Calls whose string arguments are shown to a person.
const TEXT_CALLS = /^(toast\.(success|error|info|warn|warning|show)|set[A-Z]\w*(Msg|Message|Note|Error|Err|Notice|Hint|Status|Toast|Info|Label|Text)|notify|confirm|alert|showToast|flash)$/;

const looksLikeWords = ( s ) => {
	const t = String( s ).trim();
	if ( ! /[A-Za-z]{2}/.test( t ) ) {
		return false;
	}
	if ( /^(https?:|mailto:|#|\/|\.|[a-z0-9_-]+$|[a-z]+[A-Z]\w*$|[A-Z0-9_]+$)/.test( t ) ) {
		return false; // URLs, keys, camelCase, CONSTANTS.
	}
	if ( /^[\w-]+\s*:\s*[\w#.%-]+/.test( t ) || /^\d/.test( t ) && ! /\s[A-Za-z]{3}/.test( t ) ) {
		return false; // CSS-ish "border: 1px", "100%".
	}
	return /\s/.test( t ) || /^[A-Z][a-z]/.test( t ) || /[.!?…:]$/.test( t );
};

const calleeName = ( c ) => {
	if ( ! c ) {
		return '';
	}
	if ( 'Identifier' === c.type ) {
		return c.name;
	}
	if ( 'MemberExpression' === c.type && ! c.computed ) {
		return calleeName( c.object ) + '.' + c.property.name;
	}
	return '';
};

function lintFile( file ) {
	const code = fs.readFileSync( file, 'utf8' );
	const lines = code.split( /\r?\n/ );
	const ignored = ( line ) => /wording-ignore\s*$/.test( lines[ line - 1 ] || '' ) || /wording-ignore-next-line/.test( lines[ line - 2 ] || '' );
	const ast = parse( code, file );
	const out = [];
	const add = ( node, text, why ) => {
		const line = node.loc.start.line;
		if ( ! ignored( line ) ) {
			out.push( { line, text: String( text ).trim().replace( /\s+/g, ' ' ).slice( 0, 90 ), why } );
		}
	};
	// Strings already passed to __() / _n() / sprintf() / console.* are fine.
	const wrapped = new Set();
	visit( ast, ( n ) => {
		if ( 'CallExpression' === n.type ) {
			const name = calleeName( n.callee );
			if ( /^(__|_n|sprintf|console\.\w+|require|import)$/.test( name ) || /^(classList|document|window|localStorage|sessionStorage)\b/.test( name ) || /\.(includes|startsWith|endsWith|indexOf|split|join|replace|match|test|getItem|setItem|removeItem|getAttribute|setAttribute|querySelector|querySelectorAll|getElementById|addEventListener|removeEventListener|toLocaleString|toLocaleDateString|toLocaleTimeString|padStart)$/.test( name ) ) {
				n.arguments.forEach( ( a ) => wrapped.add( a ) );
			}
		}
	} );
	visit( ast, ( n, parent, key ) => {
		if ( 'JSXText' === n.type ) {
			if ( /[A-Za-z]{2}/.test( n.value ) ) {
				// Report the line the words are on, not where the whitespace began.
				const lead = n.value.match( /^\s*/ )[ 0 ].split( '\n' ).length - 1;
				add( { loc: { start: { line: n.loc.start.line + lead } } }, n.value, 'jsx text' );
			}
			return;
		}
		if ( 'JSXAttribute' === n.type && n.value ) {
			const attr = 'JSXIdentifier' === n.name.type ? n.name.name : '';
			if ( TEXT_ATTRS.has( attr ) ) {
				const v = n.value;
				if ( 'StringLiteral' === v.type && /[A-Za-z]{2}/.test( v.value ) ) {
					add( v, v.value, `${ attr }=` );
				}
			}
			return;
		}
		if ( wrapped.has( n ) ) {
			return;
		}
		if ( 'StringLiteral' === n.type || 'TemplateLiteral' === n.type ) {
			const text = 'StringLiteral' === n.type ? n.value : n.quasis.map( ( q ) => q.value.cooked ).join( '…' );
			if ( ! looksLikeWords( text ) ) {
				return;
			}
			if ( parent && 'ObjectProperty' === parent.type && 'value' === key ) {
				const k = parent.key && ( parent.key.name || parent.key.value );
				if ( TEXT_KEYS.has( k ) ) {
					add( n, text, `${ k }:` );
				}
				return;
			}
			if ( parent && 'CallExpression' === parent.type && 'arguments' === key && TEXT_CALLS.test( calleeName( parent.callee ) ) ) {
				add( n, text, calleeName( parent.callee ) + '()' );
				return;
			}
			if ( parent && ( 'JSXExpressionContainer' === parent.type || 'ConditionalExpression' === parent.type || 'LogicalExpression' === parent.type ) ) {
				// Only when it ends up rendered: a JSX child, or a ternary/&& inside one.
				let p = parent;
				let ok = 'JSXExpressionContainer' !== p.type;
				if ( 'JSXExpressionContainer' === p.type ) {
					ok = true;
				}
				if ( ok && /\s|^[A-Z][a-z]/.test( text.trim() ) ) {
					add( n, text, 'rendered string' );
				}
				return;
			}
			if ( parent && 'ThrowStatement' !== parent.type && 'NewExpression' === parent.type && /Error$/.test( calleeName( parent.callee ) ) ) {
				add( n, text, 'error message' );
			}
		}
	} );
	return out;
}

const args = process.argv.slice( 2 );
const check = args.includes( '--check' );
const only = args.filter( ( a ) => ! a.startsWith( '--' ) ).map( ( a ) => path.resolve( root, a ) );
const files = only.length ? only : [ ...walkSources( path.join( root, 'src' ) ) ];
let total = 0;
const rows = [];
for ( const f of files ) {
	const found = lintFile( f );
	total += found.length;
	rows.push( [ found.length, path.relative( root, f ).replace( /\\/g, '/' ), found ] );
}
if ( only.length ) {
	for ( const [ , rel, found ] of rows ) {
		for ( const r of found ) {
			console.log( `${ rel }:${ r.line }  [${ r.why }]  ${ r.text }` );
		}
	}
} else {
	rows.filter( ( r ) => r[ 0 ] ).sort( ( a, b ) => b[ 0 ] - a[ 0 ] ).forEach( ( [ n, rel ] ) => console.log( String( n ).padStart( 5 ), rel ) );
}
console.log( `\n${ total } unwrapped phrase(s) in ${ rows.filter( ( r ) => r[ 0 ] ).length } file(s).` );
if ( check && total ) {
	process.exit( 1 );
}
