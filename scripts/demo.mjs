/**
 * Starts the demo shop in WordPress Playground: Node only, SQLite, everything is gone when it stops.
 *
 * PARCELPOINT_PORT  port of the shop, 8089 by default
 * MOCK_PORT         port of the stand-in for the carrier, 9420 by default
 * PARCELPOINT_WP, PARCELPOINT_PHP  versions, "latest" and 8.3 by default
 */
import { spawn } from 'node:child_process';
import { createRequire } from 'node:module';
import { existsSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { DEMO_KEY, startMock } from '../mock/server.mjs';

const root = resolve( dirname( fileURLToPath( import.meta.url ) ), '..' );

if ( existsSync( join( root, '.env' ) ) ) {
	process.loadEnvFile( join( root, '.env' ) );
}

const port = process.env.PARCELPOINT_PORT || '8089';
const mock = Number( process.env.MOCK_PORT || 9420 );
const site = `http://localhost:${ port }`;
const plugin = '/wordpress/wp-content/plugins/parcelpoint';
const mounts = [ 'parcelpoint.php', 'uninstall.php', 'src', 'assets', 'languages', 'playground' ];

await startMock( mock );

const manifest = createRequire( import.meta.url ).resolve( '@wp-playground/cli/package.json' );
const cli = join( dirname( manifest ), 'wp-playground.js' );

const child = spawn(
	process.execPath,
	[
		cli,
		'server',
		`--port=${ port }`,
		`--site-url=${ site }`,
		`--wp=${ process.env.PARCELPOINT_WP || 'latest' }`,
		`--php=${ process.env.PARCELPOINT_PHP || '8.3' }`,
		`--blueprint=${ join( root, 'playground', 'blueprint.json' ) }`,
		...mounts.flatMap( ( name ) => [ '--mount-dir', join( root, name ), `${ plugin }/${ name }` ] ),
		'--define', 'PARCELPOINT_API_KEY', DEMO_KEY,
		'--define', 'PARCELPOINT_API_URL', `http://127.0.0.1:${ mock }/v2.0/json/`,
		'--define', 'PARCELPOINT_PRINT_URL', `http://127.0.0.1:${ mock }/orders/`,
	],
	{ cwd: root, stdio: 'inherit' }
);

for ( const signal of [ 'SIGINT', 'SIGTERM' ] ) {
	process.on( signal, () => child.kill( signal ) );
}

child.on( 'exit', ( code ) => process.exit( code ?? 1 ) );
