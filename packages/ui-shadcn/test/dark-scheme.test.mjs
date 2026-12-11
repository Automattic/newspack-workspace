import { test } from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import postcss from 'postcss';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve( dirname( fileURLToPath( import.meta.url ) ), '..' );

execFileSync( process.execPath, [ join( root, 'dark-palette', 'generate.mjs' ) ], { cwd: root, stdio: 'pipe' } );
const css = postcss.parse( readFileSync( join( root, 'build', 'dark-palette', 'dark.css' ), 'utf8' ) );

const declsOf = rule => Object.fromEntries( rule.nodes.filter( n => n.type === 'decl' ).map( n => [ n.prop, n.value ] ) );
const rootRule = ( container, selector ) => container.nodes.find( n => n.type === 'rule' && n.selector === selector );

const darkRoot = rootRule( css, '.newspack-ui[data-color-scheme="dark"]' );
const autoMedia = css.nodes.find( n => n.type === 'atrule' && n.name === 'media' && /prefers-color-scheme:\s*dark/.test( n.params ) );
const autoRoot = autoMedia && rootRule( autoMedia, '.newspack-ui[data-color-scheme="auto"]' );

[
	[ 'the dark root', darkRoot ],
	[ 'the auto root inside the dark media query', autoRoot ],
].forEach( ( [ label, rule ] ) => {
	test( `${ label } sets both color schemes to dark`, () => {
		assert.ok( rule, 'root rule exists' );
		const decls = declsOf( rule );
		assert.equal( decls[ '--newspack-ui-color-scheme' ], 'dark' );
		assert.equal( decls[ '--newspack-ui-surface-color-scheme' ], 'dark' );
	} );
} );
