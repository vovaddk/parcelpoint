/**
 * Keeps the translation in step with the code, without WP-CLI or gettext.
 *
 *   npm run i18n             writes languages/parcelpoint.pot, adds new texts to the .po file, writes the .mo file
 *   npm run i18n -- --check  fails when a text is missing, not translated, or the files are not up to date
 *
 * Reads __(), _n(), _x() and their escaping relatives with literal strings, which PHPCS enforces anyway.
 */
import { existsSync, readFileSync, readdirSync, writeFileSync } from 'node:fs';
import { dirname, join, relative, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve( dirname( fileURLToPath( import.meta.url ) ), '..' );
const isCheck = process.argv.includes( '--check' );
const files = [ 'parcelpoint.php', ...readdirSync( join( root, 'src' ), { recursive: true } ).filter( ( name ) => name.endsWith( '.php' ) ).map( ( name ) => join( 'src', name ) ) ].map( ( name ) => name.replaceAll( '\\', '/' ) ).sort();
const STRING = String.raw`'((?:[^'\\]|\\.)*)'`;
const CALL = new RegExp( String.raw`\b(?:(?:esc_html|esc_attr)_(?:_|e)|__|_e|(_n))\(\s*${ STRING }(?:\s*,\s*${ STRING })?`, 'g' );
const COMMENT = /\/\* (translators: .*?) \*\/\s*$/;
const unquote = ( text ) => text.replace( /\\(['\\])/g, '$1' );
const quote = ( text ) => JSON.stringify( text );
const problems = [];

function collect() {
	const texts = new Map();
	const add = ( id, plural, reference, comment ) => {
		const entry = texts.get( id ) ?? { id, plural, references: [], comment };
		entry.references.push( reference );
		entry.comment ??= comment;
		texts.set( id, entry );
	};

	for ( const file of files ) {
		const code = readFileSync( join( root, file ), 'utf8' ).replaceAll( '\r\n', '\n' );

		for ( const match of code.matchAll( CALL ) ) {
			const before = code.slice( 0, match.index );
			const line = before.split( '\n' ).length;
			// The comment stands on the line before the call, wherever the call begins in its line.
			const comment = before.slice( 0, before.lastIndexOf( '\n' ) ).match( COMMENT )?.[ 1 ];
			add( unquote( match[ 2 ] ), match[ 1 ] ? unquote( match[ 3 ] ) : undefined, `${ file }:${ line }`, comment );
		}

		if ( file === 'parcelpoint.php' ) {
			for ( const name of [ 'Plugin Name', 'Description' ] ) {
				add( code.match( new RegExp( `\\* ${ name }:\\s*(.+)` ) )[ 1 ].trim(), undefined, `${ file }:1`, `${ name } of the plugin` );
			}
		}
	}

	return texts;
}

/** Reads the entries of our own .po file: one line per string. */
function readPo( file ) {
	const translations = new Map();

	for ( const block of existsSync( file ) ? readFileSync( file, 'utf8' ).replaceAll( '\r\n', '\n' ).split( '\n\n' ) : [] ) {
		const id = block.match( /^msgid (".*")$/m );
		const values = [ ...block.matchAll( /^msgstr(?:\[\d\])? (".*")$/gm ) ].map( ( match ) => JSON.parse( match[ 1 ] ) );

		if ( id ) {
			translations.set( JSON.parse( id[ 1 ] ), values );
		}
	}

	return translations;
}

const HEADER = ( language ) => [
	'Project-Id-Version: Parcelpoint',
	'MIME-Version: 1.0',
	'Content-Type: text/plain; charset=UTF-8',
	'Content-Transfer-Encoding: 8bit',
	...( language ? [ `Language: ${ language }`, 'Plural-Forms: nplurals=3; plural=(n%10==1 && n%100!=11 ? 0 : n%10>=2 && n%10<=4 && (n%100<12 || n%100>14) ? 1 : 2);' ] : [] ),
	'X-Domain: parcelpoint',
	'',
].join( '\n' );

function toPo( texts, translations, language ) {
	const blocks = [ `msgid ""\nmsgstr ${ quote( HEADER( language ) ) }` ];

	for ( const { id, plural, references, comment } of texts.values() ) {
		const values = translations.get( id ) ?? [];
		const lines = [ ...( comment ? [ `#. ${ comment }` ] : [] ), ...( language ? [] : [ `#: ${ references.join( ' ' ) }` ] ), `msgid ${ quote( id ) }` ];

		if ( plural === undefined ) {
			lines.push( `msgstr ${ quote( values[ 0 ] ?? '' ) }` );
		} else {
			lines.push( `msgid_plural ${ quote( plural ) }`, ...Array.from( { length: language ? 3 : 2 }, ( _, index ) => `msgstr[${ index }] ${ quote( values[ index ] ?? '' ) }` ) );
		}

		blocks.push( lines.join( '\n' ) );
	}

	return `${ blocks.join( '\n\n' ) }\n`;
}

/** Binary form that WordPress loads: header, two tables of lengths and offsets, texts. */
function toMo( texts, translations, language ) {
	const rows = [ [ '', HEADER( language ) ], ...[ ...texts.values() ].map( ( { id, plural } ) => [ plural === undefined ? id : `${ id }\0${ plural }`, translations.get( id ).join( '\0' ) ] ) ]
		.map( ( row ) => row.map( ( text ) => Buffer.from( text ) ) )
		.sort( ( [ a ], [ b ] ) => Buffer.compare( a, b ) );
	const start = 28 + rows.length * 16;
	const head = Buffer.alloc( start );
	[ 0x950412de, 0, rows.length, 28, 28 + rows.length * 8, 0, start ].forEach( ( value, index ) => head.writeUInt32LE( value, index * 4 ) );
	const parts = [ head ];
	let offset = start;

	for ( const column of [ 0, 1 ] ) {
		rows.forEach( ( row, index ) => {
			const at = 28 + column * rows.length * 8 + index * 8;
			head.writeUInt32LE( row[ column ].length, at );
			head.writeUInt32LE( offset, at + 4 );
			parts.push( row[ column ], Buffer.from( [ 0 ] ) );
			offset += row[ column ].length + 1;
		} );
	}

	return Buffer.concat( parts );
}

function save( name, content ) {
	const file = join( root, 'languages', name );
	const data = Buffer.from( content );

	if ( ! isCheck ) {
		writeFileSync( file, data );
	} else if ( ! existsSync( file ) || ! readFileSync( file ).equals( data ) ) {
		problems.push( `${ relative( root, file ) } is not up to date.` );
	}
}

const placeholders = ( text ) => ( text.match( /%(?:\d+\$)?[sd]/g ) ?? [] ).sort().join();
const texts = collect();
const translations = readPo( join( root, 'languages', 'parcelpoint-uk.po' ) );

for ( const { id, plural } of texts.values() ) {
	const values = ( translations.get( id ) ?? [] ).filter( Boolean );

	if ( values.length !== ( plural === undefined ? 1 : 3 ) ) {
		problems.push( `Not translated: ${ id }` );
	} else if ( values.some( ( value ) => placeholders( value ) !== placeholders( id ) ) ) {
		problems.push( `Different placeholders: ${ id }` );
	}
}

save( 'parcelpoint.pot', toPo( texts, new Map(), '' ) );
save( 'parcelpoint-uk.po', toPo( texts, translations, 'uk' ) );

if ( problems.length === 0 ) {
	save( 'parcelpoint-uk.mo', toMo( texts, translations, 'uk' ) );
}

console.log( problems.length ? problems.join( '\n' ) : `${ texts.size } texts, all translated.` );
process.exitCode = problems.length ? 1 : 0;
