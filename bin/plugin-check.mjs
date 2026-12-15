#!/usr/bin/env node
/**
 * Builds the distributable plugin and runs WordPress Plugin Check on it inside
 * wp-env. `wp plugin check` exits 0 even when it reports problems, so this
 * script fails whenever any error or warning is reported.
 * A clean run prints nothing.
 */
import { execFileSync, spawnSync } from 'node:child_process';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

// Plugin Check derives the expected prefix from the slug and does not know
// `aimi`, the prefix the spec sets. PHPCS (phpcs.xml.dist) enforces the same
// PrefixAllGlobals sniff with `aimi` / `AiMediaInspector`, so only these
// codes are left to it.
const prefixCodes = [ 'Hookname', 'Function', 'Constant', 'Variable', 'Class', 'Namespace' ]
	.map( ( kind ) => `WordPress.NamingConventions.PrefixAllGlobals.NonPrefixed${ kind }Found` )
	.join( ',' );

const root = join( dirname( fileURLToPath( import.meta.url ) ), '..' );

execFileSync( 'bash', [ join( root, 'bin/build.sh' ) ], { stdio: 'inherit' } );

const result = spawnSync(
	'npx',
	[
		'wp-env',
		'run',
		'cli',
		'wp',
		'plugin',
		'check',
		'/var/www/html/wp-content/plugins/ai-media-inspector/build/ai-media-inspector',
		'--slug=ai-media-inspector',
		'--format=table',
		`--ignore-codes=${ prefixCodes }`,
	],
	{ cwd: root, encoding: 'utf8' }
);

process.stdout.write( result.stdout );
process.stderr.write( result.stderr );

if ( result.status !== 0 ) {
	process.exit( result.status ?? 1 );
}

// A clean run prints nothing; every problem is listed under a `FILE:` line.
if ( /^FILE: |\t(ERROR|WARNING)\t/m.test( result.stdout ) ) {
	console.error( '\nPlugin Check reported problems.' );
	process.exit( 1 );
}
