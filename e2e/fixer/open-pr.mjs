#!/usr/bin/env node
/**
 * Open a draft pull request with the specs the fixer changed, as the bot's GitHub App.
 *
 * Usage: open-pr.mjs <tests-dir> <changed.txt> <result.json>
 *        open-pr.mjs --check    Exit 3 when a fixer pull request is already open.
 *
 * Environment: BASE_SHA, the commit the suite ran from, which the branch starts at so that a
 * change merged since is a conflict and never undone. GITHUB_APP_ID and
 * GITHUB_APP_PRIVATE_KEY: the app needs contents and pull
 * requests, read and write, on this repository alone. The commit goes through GitHub's API,
 * so GitHub signs it and no git credential reaches the machine.
 *
 * With a fixer pull request already open it does nothing: a person has not dealt with the
 * last one, and the nightly will fail on the same specs until they do.
 */
import { createSign } from 'node:crypto';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';

const repo = 'Automattic/newspack-workspace';
const prefix = 'test/e2e-fixer-';
const [ testsDir, changedFile, resultFile ] = process.argv.slice( 2 );
const checkOnly = testsDir === '--check';
const { BASE_SHA: baseSha, GITHUB_APP_ID: appId, GITHUB_APP_PRIVATE_KEY: appKey, BUILD_URL: buildUrl } = process.env;
if ( ( ! checkOnly && ( ! resultFile || ! baseSha ) ) || ! appId || ! appKey ) {
	console.error( 'usage: BASE_SHA=… GITHUB_APP_ID=… GITHUB_APP_PRIVATE_KEY=… open-pr.mjs <tests-dir> <changed.txt> <result.json>' );
	process.exit( 2 );
}

const encode = value => Buffer.from( JSON.stringify( value ) ).toString( 'base64url' );
const now = Math.floor( Date.now() / 1000 );
const unsigned = `${ encode( { alg: 'RS256', typ: 'JWT' } ) }.${ encode( { iat: now - 60, exp: now + 540, iss: appId } ) }`;
const jwt = `${ unsigned }.${ createSign( 'RSA-SHA256' ).update( unsigned ).sign( appKey.replace( /\\n/g, '\n' ), 'base64url' ) }`;

let token = jwt;
const github = async ( method, path, body ) => {
	const response = await fetch( `https://api.github.com${ path }`, {
		method,
		headers: { Authorization: `Bearer ${ token }`, Accept: 'application/vnd.github+json' },
		body: body && JSON.stringify( body ),
	} );
	const answer = await response.json();
	if ( ! response.ok || answer.errors ) {
		throw new Error( `GitHub refused ${ method } ${ path }: ${ answer.message ?? JSON.stringify( answer.errors ) }` );
	}
	return answer;
};

const installation = await github( 'GET', `/repos/${ repo }/installation` );
( { token } = await github( 'POST', `/app/installations/${ installation.id }/access_tokens`, {
	repositories: [ repo.split( '/' )[ 1 ] ],
	permissions: { contents: 'write', pull_requests: 'write' },
} ) );

const open = await github( 'GET', `/repos/${ repo }/pulls?state=open&per_page=100` );
const existing = open.find( pull => pull.head.ref.startsWith( prefix ) );
if ( existing ) {
	console.log( `A fixer pull request is already open, so none was made: ${ existing.html_url }` );
	process.exit( checkOnly ? 3 : 0 );
}
if ( checkOnly ) {
	process.exit( 0 );
}

const result = JSON.parse( readFileSync( resultFile, 'utf8' ) );
const files = readFileSync( changedFile, 'utf8' ).split( '\n' ).filter( Boolean );
// The model's words, as one line of plain text: no HTML, and no @name that notifies someone.
const line = text => String( text ?? '' ).replace( /\s+/g, ' ' ).replace( /</g, '&lt;' ).replace( /@/g, '@\u200b' ).trim();
const list = items => ( items ?? [] ).map( item => `- ${ line( item ) }` ).join( '\n' );
const title = `test(e2e): ${ line( result.title ) || 'match the specs to the stable release' }`.slice( 0, 72 );
const branch = `${ prefix }${ now }`;

await github( 'POST', `/repos/${ repo }/git/refs`, { ref: `refs/heads/${ branch }`, sha: baseSha } );
await github( 'POST', '/graphql', {
	query: 'mutation($input: CreateCommitOnBranchInput!) { createCommitOnBranch(input: $input) { commit { oid } } }',
	variables: {
		input: {
			branch: { repositoryNameWithOwner: repo, branchName: branch },
			expectedHeadOid: baseSha,
			message: { headline: title },
			fileChanges: {
				additions: files.map( file => ( {
					path: `e2e/tests/${ file }`,
					contents: readFileSync( join( testsDir, file ) ).toString( 'base64' ),
				} ) ),
			},
		},
	},
} );
const pull = await github( 'POST', `/repos/${ repo }/pulls`, {
	title,
	head: branch,
	base: 'main',
	draft: true,
	body: `The nightly end-to-end run is failing. ${ line( result.cause ) }

## What changes

${ list( result.changes ) }

The e2e fixer, an AI agent, wrote this change. The whole suite then passed on a rebuilt test site, on desktop and mobile. Check that each new expectation is what the product should do, not only what it does.

## How to test

1. Read the changed expectations against the \`release\` branch.
2. After the merge, check that the next nightly run passes.

<details>
<summary><strong>Technical details</strong></summary>

${ list( result.evidence ) }
${ buildUrl ? `\nBuild: ${ buildUrl }\n` : '' }
</details>`,
} );
console.log( `Draft pull request: ${ pull.html_url }` );
