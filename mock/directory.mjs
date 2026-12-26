/**
 * Invented directory: real names of cities, made-up identifiers, numbers and addresses.
 */
import { createHash } from 'node:crypto';

const CITIES = [
	[ 'Київ', 'Київська', 260 ], [ 'Харків', 'Харківська', 120 ], [ 'Одеса', 'Одеська', 110 ], [ 'Дніпро', 'Дніпропетровська', 100 ],
	[ 'Львів', 'Львівська', 100 ], [ 'Запоріжжя', 'Запорізька', 60 ], [ 'Вінниця', 'Вінницька', 50 ], [ 'Полтава', 'Полтавська', 45 ],
	[ 'Чернігів', 'Чернігівська', 40 ], [ 'Черкаси', 'Черкаська', 40 ], [ 'Житомир', 'Житомирська', 35 ], [ 'Суми', 'Сумська', 35 ],
	[ 'Хмельницький', 'Хмельницька', 35 ], [ 'Чернівці', 'Чернівецька', 30 ], [ 'Рівне', 'Рівненська', 30 ], [ 'Тернопіль', 'Тернопільська', 30 ],
	[ 'Івано-Франківськ', 'Івано-Франківська', 30 ], [ 'Луцьк', 'Волинська', 25 ], [ 'Ужгород', 'Закарпатська', 20 ],
	[ 'Кропивницький', 'Кіровоградська', 20 ], [ 'Біла Церква', 'Київська', 15 ], [ 'Кам’янець-Подільський', 'Хмельницька', 10 ],
	[ 'Миколаїв', 'Миколаївська', 30 ], [ 'Миколаїв', 'Львівська', 4 ], [ 'Яремче', 'Івано-Франківська', 3 ], [ 'Щастливе', 'Київська', 2 ],
];
const STREETS = [ 'Садова', 'Соборна', 'Шевченка', 'Лесі Українки', 'Київська', 'Зелена', 'Паркова', 'Героїв', 'Франка', 'Сонячна', 'Польова', 'Вокзальна' ];
const BRANCH = '841339c7-591a-42e2-8233-7a0a00f0ed6f';
const CARGO = '9a68df70-0267-42a8-bb5c-37f427e36ee4';
const LOCKER = 'f9316480-5f2d-425d-bc2c-ac7cd29decf0';

/**
 * An identifier that looks like the carrier's and is always the same for the same text.
 *
 * @param {string} text Text.
 * @return {string} Identifier.
 */
export function ref( text ) {
	return createHash( 'md5' ).update( `parcelpoint mock ${ text }` ).digest( 'hex' ).replace( /^(.{8})(.{4})(.{4})(.{4})(.{12})$/, '$1-$2-$3-$4-$5' );
}

export const cities = CITIES.map( ( [ name, area ] ) => ( { Ref: ref( `${ name }, ${ area }` ), Description: name, AreaDescription: area } ) );

export const points = CITIES.flatMap( ( [ , , count ], cityIndex ) =>
	Array.from( { length: count }, ( _, index ) => {
		const city = cities[ cityIndex ];
		const isLocker = index % 5 >= 3;
		const isCargo = index === 0;
		const number = isLocker ? 5000 + cityIndex * 300 + index : index + 1 - 2 * Math.floor( index / 5 );
		const address = `вул. ${ STREETS[ ( index * 7 + cityIndex ) % STREETS.length ] }, ${ 1 + ( ( index * 13 + cityIndex * 5 ) % 98 ) }`;
		const limit = isCargo ? 1000 : 30;

		return {
			Ref: ref( `${ city.Ref } ${ index }` ),
			CityRef: city.Ref,
			CityDescription: city.Description,
			Number: String( number ),
			Description: isLocker ? `Поштомат №${ number }: ${ address }` : `Відділення №${ number } (до ${ limit } кг): ${ address }`,
			TypeOfWarehouse: isLocker ? LOCKER : isCargo ? CARGO : BRANCH,
			CategoryOfWarehouse: isLocker ? 'Postomat' : 'Branch',
			// One branch per bigger city is closed, so that this case can be seen too.
			WarehouseStatus: index === 11 ? 'NotWorking' : 'Working',
			DenyToSelect: '0',
			TotalMaxWeightAllowed: '0',
			PlaceMaxWeightAllowed: isLocker ? '20' : String( limit ),
			ReceivingLimitationsOnDimensions: isLocker ? { Width: 40, Height: 30, Length: 60 } : isCargo ? { Width: 170, Height: 170, Length: 300 } : { Width: 70, Height: 70, Length: 120 },
		};
	} )
);
