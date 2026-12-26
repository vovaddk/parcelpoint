/**
 * Runs the PHP of this computer with the extensions the tools need.
 *
 * PHP for Windows ships them switched off. Instead of touching its configuration this writes an ini file to
 * .cache/ and names it in PHPRC, which child processes inherit.
 *
 * Usage: node scripts/php.mjs vendor/bin/phpunit [arguments]
 */
import { execFileSync, spawnSync } from 'node:child_process';
import { existsSync, mkdirSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const NEEDED = [ 'curl', 'fileinfo', 'mbstring', 'openssl', 'pdo_sqlite' ];
const root = resolve( dirname( fileURLToPath( import.meta.url ) ), '..' );

export function phpEnvironment( extra = [] ) {
	const [ binary, ...loaded ] = execFileSync( 'php', [ '-r', 'echo PHP_BINARY, "\\n", implode( "\\n", get_loaded_extensions() );' ], { encoding: 'utf8' } )
		.toLowerCase()
		.split( /\r?\n/ );
	const missing = [ ...NEEDED, ...extra ].filter( ( name ) => ! loaded.includes( name ) );

	if ( missing.length === 0 ) {
		return process.env;
	}

	const extensions = join( dirname( binary ), 'ext' );
	const absent = missing.filter( ( name ) => ! existsSync( join( extensions, `php_${ name }.dll` ) ) );

	if ( absent.length > 0 ) {
		throw new Error( `This PHP has no ${ absent.join( ', ' ) }. Install the extensions, or use "npm run test:integration".` );
	}

	// One folder for each set: scripts that run at the same time must not change the file of another one.
	const folder = join( root, '.cache', 'php', missing.join( '-' ) );
	mkdirSync( folder, { recursive: true } );
	writeFileSync(
		join( folder, 'php.ini' ),
		[ `extension_dir="${ extensions }"`, ...missing.map( ( name ) => `extension=${ name }` ), '' ].join( '\n' )
	);

	return { ...process.env, PHPRC: folder };
}

if ( process.argv[ 1 ] === fileURLToPath( import.meta.url ) ) {
	// PHPCS and PHPStan keep their caches here and do not create the folder.
	mkdirSync( join( root, '.cache' ), { recursive: true } );

	const { status, error } = spawnSync( 'php', process.argv.slice( 2 ), { cwd: root, env: phpEnvironment(), stdio: 'inherit' } );

	if ( error ) {
		throw error;
	}

	process.exitCode = status ?? 1;
}
