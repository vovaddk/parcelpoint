/**
 * Stand-in for the Nova Poshta API 2.0: the methods Parcelpoint uses, an invented directory and faults on demand.
 *
 * It was written from open-source clients of the API and never compared with the live service.
 *
 * MOCK_PORT  port, 9420 by default
 * MOCK_HOST  address to listen on, 127.0.0.1 by default
 *
 * Faults: POST /_control with {"mode": "down", "method": "save", "times": 1, "seconds": 5}. "save" exists in
 * two models, so "InternetDocumentGeneral.save" works too. An empty method means all of them, and without "times" the
 * fault stays until the next change. http://localhost:9420/ has buttons for that.
 */
import { createServer } from 'node:http';
import { pathToFileURL } from 'node:url';
import { cities, points, ref } from './directory.mjs';

/** The only key the stand-in accepts. It is no secret and works nowhere else. */
export const DEMO_KEY = 'parcelpointdemo0000000000000000';

const MODES = {
	ok: 'Everything works',
	slow: 'Answers after some seconds',
	down: 'Answers with HTTP 503',
	refuse: 'Cuts the connection before doing anything',
	lost: 'Does the work, then cuts the connection',
	garbage: 'Answers with an HTML page',
	limit: 'Asks for fewer requests',
	reject: 'Refuses with an error message',
};
const SENDER = { Ref: ref( 'sender' ), Description: 'Приватна особа', FirstName: 'Демо', LastName: 'Продавець' };
const SENDER_CONTACT = { Ref: ref( 'sender contact' ), Description: 'Продавець Демо', Phones: '380000000000' };
const STATUS = {
	1: 'Відправник самостійно створив цю накладну, але ще не надав до відправки',
	2: 'Видалено',
	3: 'Номер не знайдено',
	5: 'Відправлення прямує до міста одержувача',
	7: 'Прибув на відділення',
	8: 'Прибув на відділення (завантажено в Поштомат)',
	9: 'Відправлення отримано',
	103: 'Відмова одержувача',
};

const FRESH = { mode: 'ok', method: '', times: 0, seconds: 5 };
let fault = { ...FRESH };
let labels = new Map();
let recipients = new Map();
let log = [];
let serial = 0;

class Refusal extends Error {
	constructor( message, code ) {
		super( message );
		this.code = code;
	}
}

const refuse = ( message, code = '20000100000' ) => {
	throw new Refusal( message, code );
};
const pointByRef = new Map( points.map( ( point ) => [ point.Ref, point ] ) );
const cityByRef = new Map( cities.map( ( city ) => [ city.Ref, city ] ) );
const today = () => new Date( Date.now() ).toLocaleDateString( 'uk-UA', { timeZone: 'Europe/Kyiv', day: '2-digit', month: '2-digit', year: 'numeric' } );
const toNumber = ( day ) => Number( String( day ).slice( 0, 10 ).split( '.' ).reverse().join( '' ) );

function page( rows, { Page = '1', Limit = '500' } ) {
	const size = Math.min( 500, Number( Limit ) || 500 );
	const from = ( Math.max( 1, Number( Page ) ) - 1 ) * size;

	return { data: rows.slice( from, from + size ), info: { totalCount: rows.length } };
}

function price( { CitySender, CityRecipient, Weight, Cost } ) {
	if ( ! cityByRef.has( CitySender ) || ! cityByRef.has( CityRecipient ) ) {
		refuse( 'City is incorrect', '20000100024' );
	}

	return Math.round( ( CitySender === CityRecipient ? 60 : 80 ) + Math.max( 0, Number( Weight ) - 2 ) * 5 + Number( Cost ) * 0.005 );
}

const methods = {
	getCities: ( properties ) => page( cities, properties ),
	getWarehouses: ( properties ) => page( points, properties ),
	getDocumentPrice: ( properties ) => ( { data: [ { Cost: price( properties ), AssessedCost: Number( properties.Cost ) } ] } ),
	getCounterparties: () => ( { data: [ SENDER ] } ),
	getCounterpartyContactPersons: ( { Ref } ) => ( { data: Ref === SENDER.Ref ? [ SENDER_CONTACT ] : [] } ),
	'CounterpartyGeneral.save'( { FirstName, LastName, Phone } ) {
		if ( ! FirstName || ! LastName ) {
			refuse( 'FirstName or LastName is empty', '20000100101' );
		}

		if ( ! /^380\d{9}$/.test( Phone ) ) {
			refuse( 'Phone is incorrect', '20000100102' );
		}

		const Ref = ref( `recipient ${ LastName } ${ FirstName } ${ Phone }` );
		const contact = ref( `contact ${ Ref }` );
		recipients.set( Ref, contact );

		return { data: [ { Ref, FirstName, LastName, ContactPerson: { success: true, data: [ { Ref: contact } ] } } ] };
	},
	'InternetDocumentGeneral.save'( properties ) {
		const to = pointByRef.get( properties.RecipientAddress );
		const seat = properties.OptionsSeat?.[ 0 ];

		if ( properties.Sender !== SENDER.Ref || properties.ContactSender !== SENDER_CONTACT.Ref || ! pointByRef.has( properties.SenderAddress ) ) {
			refuse( 'Sender is incorrect', '20000200100' );
		}

		if ( ! to || recipients.get( properties.Recipient ) !== properties.ContactRecipient ) {
			refuse( 'Recipient is incorrect', '20000200101' );
		}

		if ( toNumber( properties.DateTime ) < toNumber( today() ) ) {
			refuse( 'DateTime is in the past', '20000200102' );
		}

		if ( to.CategoryOfWarehouse === 'Postomat' && ( properties.PayerType === 'Recipient' || ! seat ) ) {
			refuse( 'Payer or dimensions are not allowed for a parcel locker', '20000201109' );
		}

		if ( ! ( Number( properties.Weight ) >= 0.1 ) || Number( properties.Weight ) > Number( to.PlaceMaxWeightAllowed ) ) {
			refuse( 'Weight is incorrect', '20000200103' );
		}

		const label = {
			Ref: ref( `label ${ ++serial } ${ Date.now() }` ),
			IntDocNumber: `2045${ String( Date.now() ).slice( -6 ) }${ String( serial ).padStart( 4, '0' ) }`,
			CostOnSite: price( properties ),
			EstimatedDeliveryDate: new Date( Date.now() + 2 * 86_400_000 ).toLocaleDateString( 'uk-UA' ),
			InfoRegClientBarcodes: properties.InfoRegClientBarcodes,
			DateTime: properties.DateTime,
			code: 1,
			to: `${ cityByRef.get( to.CityRef ).Description }, ${ to.Description }`,
		};
		labels.set( label.IntDocNumber, label );

		return { data: [ label ] };
	},
	getDocumentList( { DateTimeFrom, DateTimeTo, Page = '1' } ) {
		const rows = [ ...labels.values() ].filter( ( { DateTime } ) => toNumber( DateTime ) >= toNumber( DateTimeFrom ) && toNumber( DateTime ) <= toNumber( DateTimeTo ) );
		return page( rows, { Page, Limit: '100' } );
	},
	delete( { DocumentRefs } ) {
		const label = [ ...labels.values() ].find( ( { Ref } ) => [ DocumentRefs ].flat().includes( Ref ) );

		if ( ! label ) {
			refuse( 'Document not found', '20000300100' );
		}

		if ( label.code !== 1 ) {
			refuse( 'Document is already on its way', '20000300101' );
		}

		labels.delete( label.IntDocNumber );
		return { data: [ { Ref: label.Ref } ] };
	},
	getStatusDocuments( { Documents } ) {
		if ( Documents.length > 100 ) {
			refuse( 'Too many documents', '20000400100' );
		}

		return {
			data: Documents.map( ( { DocumentNumber } ) => {
				const code = labels.get( DocumentNumber )?.code ?? 3;
				return { Number: DocumentNumber, StatusCode: String( code ), Status: STATUS[ code ] ?? `Status ${ code }` };
			} ),
		};
	},
};

/**
 * Does what the API would do.
 *
 * @param {Object} request Decoded request.
 * @return {Object} Envelope.
 */
function call( { apiKey, modelName, calledMethod, methodProperties } ) {
	const envelope = { success: true, data: [], errors: [], warnings: [], info: [], messageCodes: [], errorCodes: [], warningCodes: [], infoCodes: [] };

	try {
		if ( ! [ 'getCities', 'getWarehouses' ].includes( calledMethod ) && apiKey !== DEMO_KEY ) {
			refuse( 'API key is invalid', '20000200068' );
		}

		const method = methods[ `${ modelName }.${ calledMethod }` ] ?? methods[ calledMethod ] ?? refuse( `Method ${ calledMethod } does not exist` );
		return { ...envelope, ...method( methodProperties ?? {} ) };
	} catch ( error ) {
		if ( error instanceof Refusal ) {
			return { ...envelope, success: false, errors: [ error.message ], errorCodes: [ error.code ] };
		}

		throw error;
	}
}

/** The fault for a method, if there is one. */
function takeFault( method, model ) {
	if ( fault.mode === 'ok' || ( fault.method && fault.method !== method && fault.method !== `${ model }.${ method }` ) ) {
		return 'ok';
	}

	const { mode } = fault;

	if ( fault.times > 0 && --fault.times === 0 ) {
		fault = { ...FRESH };
	}

	return mode;
}

/** A valid PDF with one line of text. */
function pdf( line ) {
	const stream = `BT /F1 14 Tf 20 250 Td (TEST LABEL, NOT FOR SHIPPING) Tj 0 -30 Td (${ line.replace( /[^\w ]/g, '' ) }) Tj ET`;
	const objects = [
		'<< /Type /Catalog /Pages 2 0 R >>',
		'<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
		'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 283 283] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
		`<< /Length ${ stream.length } >>\nstream\n${ stream }\nendstream`,
		'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
	];
	let file = '%PDF-1.4\n';
	const offsets = objects.map( ( object, index ) => {
		const offset = file.length;
		file += `${ index + 1 } 0 obj\n${ object }\nendobj\n`;
		return offset;
	} );
	const start = file.length;
	file += `xref\n0 ${ objects.length + 1 }\n0000000000 65535 f \n${ offsets.map( ( offset ) => `${ String( offset ).padStart( 10, '0' ) } 00000 n \n` ).join( '' ) }`;

	return `${ file }trailer\n<< /Size ${ objects.length + 1 } /Root 1 0 R >>\nstartxref\n${ start }\n%%EOF\n`;
}

const escape = ( text ) => String( text ).replace( /[&<>"]/g, ( character ) => `&#${ character.charCodeAt( 0 ) };` );

function controlPage() {
	const modes = Object.entries( MODES ).map( ( [ mode, text ] ) => `<label><input type="radio" name="mode" value="${ mode }"${ mode === fault.mode ? ' checked' : '' }> ${ text }</label>` ).join( '' );
	const rows = [ ...labels.values() ].map( ( label ) => `<tr><td>${ escape( label.IntDocNumber ) }<td>${ escape( label.InfoRegClientBarcodes ) }<td>${ escape( label.to ) }<td><form method="post" action="/_track"><input type="hidden" name="number" value="${ escape( label.IntDocNumber ) }"><select name="code" aria-label="Status">${ Object.entries( STATUS ).map( ( [ code, text ] ) => `<option value="${ code }"${ Number( code ) === label.code ? ' selected' : '' }>${ code } ${ text }</option>` ).join( '' ) }</select> <button>Set</button></form>` ).join( '' );

	return `<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>Mock carrier</title>
<style>body{font:16px/1.5 system-ui;max-width:60rem;margin:2rem auto;padding:0 1rem}label{display:block}td,th{padding:.25rem .75rem .25rem 0;text-align:start}</style>
<h1>Mock carrier</h1><p>Stand-in for the Nova Poshta API. Nothing here reaches the real carrier.</p>
<form method="post" action="/_control"><fieldset><legend>Behaviour</legend>${ modes }<label>Only for method <input name="method" value="${ escape( fault.method ) }" placeholder="save"></label>
<label>Seconds, when slow <input name="seconds" value="${ fault.seconds }" size="3"></label><p><button>Apply</button></p></fieldset></form>
<h2>Labels</h2><table><tr><th>Number<th>Reference<th>To<th>Status</tr>${ rows }</table>`;
}

async function read( request ) {
	const chunks = [];

	for await ( const chunk of request ) {
		chunks.push( chunk );
	}

	return Buffer.concat( chunks ).toString();
}

const decode = ( body, type = '' ) => ( type.includes( 'json' ) ? JSON.parse( body || '{}' ) : Object.fromEntries( new URLSearchParams( body ) ) );

async function handle( request, response ) {
	const { pathname } = new URL( request.url, 'http://mock' );
	const body = await read( request );
	const isForm = ( request.headers[ 'content-type' ] ?? '' ).includes( 'form' );
	const send = ( status, type, content ) => response.writeHead( status, { 'Content-Type': type } ).end( content );
	const json = ( data ) => ( isForm ? response.writeHead( 303, { Location: '/' } ).end() : send( 200, 'application/json', JSON.stringify( data ) ) );

	if ( request.method === 'GET' && pathname === '/' ) {
		return send( 200, 'text/html; charset=utf-8', controlPage() );
	}

	if ( request.method === 'POST' && pathname === '/_control' ) {
		const wanted = decode( body, request.headers[ 'content-type' ] );

		if ( ! Object.hasOwn( MODES, wanted.mode ) ) {
			return send( 400, 'text/plain', 'Unknown mode' );
		}

		fault = { ...FRESH, mode: wanted.mode, method: wanted.method ?? '', times: Number( wanted.times ?? 0 ), seconds: Math.min( 60, Number( wanted.seconds ?? 5 ) ) };
		return json( fault );
	}

	if ( request.method === 'POST' && pathname === '/_track' ) {
		const { number, code } = decode( body, request.headers[ 'content-type' ] );
		const label = labels.get( number );

		if ( label ) {
			label.code = Number( code );
		}

		return json( label ?? null );
	}

	if ( request.method === 'POST' && pathname === '/_reset' ) {
		fault = { ...FRESH };
		labels = new Map();
		recipients = new Map();
		log = [];
		return json( {} );
	}

	if ( pathname === '/_state' ) {
		return json( { fault, labels: [ ...labels.values() ], log } );
	}

	const isPrint = request.method === 'GET' && pathname.startsWith( '/orders/printMarking100x100/' );

	if ( ! isPrint && ( request.method !== 'POST' || pathname !== '/v2.0/json/' ) ) {
		return send( 404, 'text/plain', 'Not found' );
	}

	const input = isPrint ? { calledMethod: 'print' } : JSON.parse( body );
	log.push( { method: input.calledMethod, model: input.modelName, properties: input.methodProperties, hasKey: !! input.apiKey } );
	const { seconds } = fault;
	const mode = takeFault( input.calledMethod, input.modelName );
	const answer = () => {
		if ( isPrint ) {
			const [ , label, , , , key ] = decodeURIComponent( pathname ).slice( '/orders/printMarking100x100/'.length ).split( '/' );
			const found = [ ...labels.values() ].find( ( { Ref } ) => Ref === label );
			return found && key === DEMO_KEY ? send( 200, 'application/pdf', pdf( found.IntDocNumber ) ) : send( 200, 'text/html', 'Not found' );
		}

		return json( call( input ) );
	};

	switch ( mode ) {
		case 'slow':
			return setTimeout( answer, seconds * 1000 );
		case 'down':
			return send( 503, 'text/html', '<h1>Service unavailable</h1>' );
		case 'refuse':
			return request.socket.destroy();
		case 'lost':
			call( input );
			return request.socket.destroy();
		case 'garbage':
			return send( 200, 'text/html', '<h1>Maintenance</h1>' );
		case 'limit':
			return json( { success: false, data: [], errors: [ 'To many requests' ], errorCodes: [] } );
		case 'reject':
			return json( { success: false, data: [], errors: [ 'Refused by the stand-in' ], errorCodes: [ '20000999999' ] } );
		default:
			return answer();
	}
}

/**
 * Starts the server.
 *
 * @param {number} port Port.
 * @param {string} host Address.
 * @return {Promise<import('node:http').Server>} Server.
 */
export function startMock( port = 9420, host = '127.0.0.1' ) {
	const server = createServer( ( request, response ) => {
		handle( request, response ).catch( ( error ) => {
			console.error( error );
			response.writeHead( 500 ).end();
		} );
	} );

	return new Promise( ( resolve, reject ) => {
		server.once( 'error', reject );
		server.listen( port, host, () => {
			console.log( `Mock carrier: http://localhost:${ port }/` );
			resolve( server );
		} );
	} );
}

if ( process.argv[ 1 ] && import.meta.url === pathToFileURL( process.argv[ 1 ] ).href ) {
	await startMock( Number( process.env.MOCK_PORT || 9420 ), process.env.MOCK_HOST );
}
