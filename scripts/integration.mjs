/**
 * Runs the integration tests without a database server: WordPress and WooCommerce on SQLite, with the PHP of this
 * computer. Both kinds of order storage are tested at the same time, each with its own database and its own stand-in
 * for the carrier.
 *
 * SQLite proves nothing about parallel requests in MySQL. That test is skipped here and needs
 * "npm run test:integration", which runs everything on MariaDB.
 *
 * Usage: npm run test:sqlite [-- --filter name]
 *
 * TEST_WP, TEST_WC  versions, by default the highest downloaded WordPress and WooCommerce 11.4.1
 */
import { spawn, spawnSync } from 'node:child_process';
import { copyFileSync, cpSync, existsSync, mkdirSync, readdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { homedir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { phpEnvironment } from './php.mjs';

const root = resolve( dirname( fileURLToPath( import.meta.url ) ), '..' );
const wpVersion = process.env.TEST_WP ?? '';
const wcVersion = process.env.TEST_WC || '11.4.1';
const work = join( root, '.cache', `integration-${ wpVersion || 'latest' }-${ wcVersion }` );
const site = join( work, 'wordpress' );
const base = phpEnvironment( [ 'zip' ] );
const slashes = ( path ) => path.replaceAll( '\\', '/' );

function unzip( archive, folder ) {
	const code = '$z = new ZipArchive(); exit( true === $z->open( $argv[1] ) && $z->extractTo( $argv[2] ) ? 0 : 1 );';
	const { status, error } = spawnSync( 'php', [ '-r', code, archive, folder ], { env: base, stdio: 'inherit' } );

	if ( error || status !== 0 ) {
		throw error ?? new Error( `Could not unpack ${ archive }.` );
	}
}

/** The WordPress that Playground has downloaded for the demo. */
function wordpressArchive() {
	const folder = join( homedir(), '.wordpress-playground' );
	const archives = existsSync( folder ) ? readdirSync( folder ).filter( ( name ) => /^\d[\d.]*\.zip$/.test( name ) && name.startsWith( wpVersion ) ) : [];

	if ( archives.length === 0 ) {
		throw new Error( `WordPress ${ wpVersion } not found. Run "npm run demo" once (with PARCELPOINT_WP for another version), it downloads one.` );
	}

	return join( folder, archives.sort( ( a, b ) => b.localeCompare( a, 'en', { numeric: true } ) )[ 0 ] );
}

async function woocommerceArchive() {
	const file = join( root, '.cache', `woocommerce.${ wcVersion }.zip` );

	if ( ! existsSync( file ) ) {
		const response = await fetch( `https://downloads.wordpress.org/plugin/woocommerce.${ wcVersion }.zip` );

		if ( ! response.ok ) {
			throw new Error( `WooCommerce ${ wcVersion }: HTTP ${ response.status }` );
		}

		writeFileSync( file, Buffer.from( await response.arrayBuffer() ) );
	}

	return file;
}

mkdirSync( work, { recursive: true } );

if ( ! existsSync( join( site, 'wp-content', 'db.php' ) ) ) {
	const unpacked = join( work, 'unpacked' );
	unzip( wordpressArchive(), unpacked );
	const nested = join( unpacked, 'wordpress' );
	cpSync( existsSync( nested ) ? nested : unpacked, site, { recursive: true } );
	rmSync( unpacked, { recursive: true } );
	unzip( await woocommerceArchive(), join( site, 'wp-content', 'plugins' ) );

	const cli = dirname( createRequire( import.meta.url ).resolve( '@wp-playground/cli/package.json' ) );
	unzip( join( cli, 'sqlite-database-integration.zip' ), join( work, 'sqlite' ) );
	const [ driver ] = readdirSync( join( work, 'sqlite' ) );
	const target = join( site, 'wp-content', 'plugins', 'sqlite-database-integration' );
	cpSync( join( work, 'sqlite', driver ), target, { recursive: true } );
	writeFileSync(
		join( site, 'wp-content', 'db.php' ),
		readFileSync( join( target, 'db.copy' ), 'utf8' )
			.replaceAll( '{SQLITE_IMPLEMENTATION_FOLDER_PATH}', slashes( target ) )
			.replaceAll( '{SQLITE_PLUGIN}', 'sqlite-database-integration/load.php' )
	);
}

copyFileSync( join( root, 'tests', 'Integration', 'wp-config.php' ), join( site, 'wp-config.php' ) );
const plugin = join( site, 'wp-content', 'plugins', 'parcelpoint' );
rmSync( plugin, { recursive: true, force: true } );

for ( const name of [ 'parcelpoint.php', 'uninstall.php', 'src', 'assets', 'languages' ] ) {
	cpSync( join( root, name ), join( plugin, name ), { recursive: true } );
}

/** Runs a program and keeps its output, so that the two runs do not mix on the screen. */
function run( command, args, env ) {
	return new Promise( ( done ) => {
		const child = spawn( command, args, { cwd: root, env } );
		let output = '';
		child.stdout.on( 'data', ( chunk ) => ( output += chunk ) );
		child.stderr.on( 'data', ( chunk ) => ( output += chunk ) );
		child.on( 'error', ( error ) => done( { status: 1, output: String( error ) } ) );
		child.on( 'exit', ( status ) => done( { status: status ?? 1, output } ) );
	} );
}

async function test( storage, port ) {
	const database = join( work, `database-${ storage }` );
	rmSync( database, { recursive: true, force: true } );
	mkdirSync( database );
	const env = {
		...base,
		WP_ROOT: slashes( site ),
		TEST_DB_ENGINE: 'sqlite',
		TEST_DB_DIR: `${ slashes( database ) }/`,
		TEST_DB_NAME: 'parcelpoint_test',
		TEST_ORDER_STORAGE: storage,
		TEST_MOCK_URL: `http://127.0.0.1:${ port }`,
	};
	const mock = spawn( process.execPath, [ 'mock/server.mjs' ], { cwd: root, env: { ...process.env, MOCK_PORT: String( port ) }, stdio: [ 'ignore', 'pipe', 'inherit' ] } );
	await new Promise( ( ready ) => mock.stdout.once( 'data', ready ) );
	const steps = [
		[ 'tests/Integration/install.php', 'wordpress' ],
		[ 'tests/Integration/install.php', 'shop' ],
		[ '-d', 'memory_limit=512M', 'vendor/bin/phpunit', '-c', 'tests/Integration/phpunit.xml', ...process.argv.slice( 2 ) ],
	];
	let result = { status: 0 };

	for ( const step of steps ) {
		result = await run( 'php', step, env );
		console.log( `[orders: ${ storage }] ${ result.output.trim() }\n` );

		if ( result.status !== 0 ) {
			break;
		}
	}

	mock.kill();
	return result.status;
}

const results = await Promise.all( [ test( 'hpos', 9431 ), test( 'posts', 9432 ) ] );
process.exitCode = Math.max( ...results );
