import { AxeBuilder } from '@axe-core/playwright';
import { expect, test as base } from '@playwright/test';

export const AUTH = 'tests/e2e/.auth/admin.json';

const MOCK = `http://127.0.0.1:${ process.env.MOCK_PORT || 9420 }`;
const TAGS = [ 'wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice' ];
const API = '/wp-json/wc/store/v1';

export const CUSTOMER = { first_name: 'Олена', last_name: 'Тестова', phone: '067 123 45 67', email: 'olena@example.com' };

/** Fails with the list of problems axe finds inside the selector. */
export async function expectAccessible( page, selector ) {
	const { violations } = await new AxeBuilder( { page } ).include( selector ).withTags( TAGS ).analyze();

	expect( violations.map( ( { id, nodes } ) => [ id, nodes.map( ( node ) => node.html ) ] ) ).toEqual( [] );
}

/** Asks the stand-in for the carrier. */
export async function mock( path, body ) {
	const response = await fetch( MOCK + path, body ? { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify( body ) } : {} );

	return response.json();
}

export async function fillCart( page, slug = 'notebook' ) {
	await page.goto( `/product/${ slug }/` );
	await page.getByRole( 'button', { name: 'Add to cart', exact: true } ).first().click();
	await expect( page.getByText( 'has been added to your cart' ).first() ).toBeVisible();
}

export const cityField = ( page ) => page.getByRole( 'combobox', { name: 'City or village' } );
export const pointField = ( page ) => page.getByRole( 'combobox', { name: 'Branch or parcel locker' } );
export const options = ( page ) => page.getByRole( 'listbox' ).getByRole( 'option' );

/** Chooses a city and the first point with this text. */
export async function choosePoint( page, city, point ) {
	await cityField( page ).fill( city );
	await options( page ).first().click();
	await expect( pointField( page ) ).toBeEnabled();
	await pointField( page ).fill( point );
	await options( page ).filter( { hasText: point } ).first().click();
	await expect( pointField( page ) ).toHaveValue( new RegExp( point ) );
}

/** Places an order without a browser, through the same API as the Checkout block. */
export async function placeOrder( playwright, baseURL, city = 'Львів' ) {
	const shop = await playwright.request.newContext( { baseURL } );
	const get = async ( url ) => ( await shop.get( url ) ).json();
	const cart = await shop.get( `${ API }/cart` );
	const headers = { Nonce: cart.headers().nonce };
	const post = async ( path, data ) => {
		const response = await shop.post( API + path, { headers, data } );
		expect( response.ok(), await response.text() ).toBe( true );
		return response.json();
	};
	const [ product ] = await get( `${ API }/products?slug=notebook` );
	const [ { ref } ] = await get( `/wp-json/parcelpoint/v1/cities?search=${ encodeURIComponent( city ) }` );
	const [ point ] = await get( `/wp-json/parcelpoint/v1/points?city=${ ref }&kind=branch` );
	const { email, ...person } = CUSTOMER;
	const address = { ...person, country: 'UA', address_1: '', city: '', state: '', postcode: '' };

	await post( '/cart/add-item', { id: product.id, quantity: 1 } );
	await post( '/cart/update-customer', { shipping_address: address } );
	await post( '/cart/extensions', { namespace: 'parcelpoint', data: { city: ref, point: point.ref } } );
	const order = await post( '/checkout', {
		billing_address: { ...address, email },
		shipping_address: address,
		payment_method: 'bacs',
		extensions: { parcelpoint: { point: point.ref } },
	} );
	await shop.dispose();

	return { id: order.order_id, point: point.name };
}

export const test = base.extend( {
	/** Errors of the page that nobody expected. */
	pageErrors: [
		async ( { page }, use ) => {
			const errors = [];
			page.on( 'pageerror', ( error ) => errors.push( error.message ) );
			await use( errors );
			expect( errors ).toEqual( [] );
		},
		{ auto: true },
	],
} );

test.beforeEach( () => mock( '/_reset', {} ) );

export { expect };
