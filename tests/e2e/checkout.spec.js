import { CUSTOMER, choosePoint, cityField, expect, expectAccessible, fillCart, mock, options, placeOrder, pointField, test } from './support.js';

const price = ( page ) => page.locator( '.wc-block-components-totals-shipping, .woocommerce-shipping-totals' ).first();

async function fillBlockForm( page ) {
	await page.getByLabel( 'Email address' ).fill( CUSTOMER.email );
	await page.getByLabel( 'First name' ).fill( CUSTOMER.first_name );
	await page.getByLabel( 'Last name' ).fill( CUSTOMER.last_name );
	await page.getByLabel( 'Phone' ).fill( CUSTOMER.phone );
}

test( 'Checkout block: choose with the keyboard and order', async ( { page } ) => {
	await fillCart( page );
	await page.goto( '/checkout/' );
	await fillBlockForm( page );

	// Without a point there is no order.
	await page.getByRole( 'button', { name: 'Place Order' } ).click();
	await expect( page.locator( '.parcelpoint-error', { hasText: 'Please choose' } ) ).toBeVisible();

	await cityField( page ).focus();
	await page.keyboard.type( 'Lviv' );
	await expect( options( page ).first() ).toContainText( 'Львів' );
	await page.keyboard.press( 'ArrowDown' );
	await page.keyboard.press( 'Enter' );
	await expect( cityField( page ) ).toHaveValue( /Львів/ );
	await expect( pointField( page ) ).toBeEnabled();

	await pointField( page ).focus();
	await page.keyboard.press( 'ArrowDown' );
	await expect( options( page ).nth( 2 ) ).toBeVisible();
	await expectAccessible( page, '.parcelpoint-picker' );
	await page.keyboard.press( 'ArrowDown' );
	await page.keyboard.press( 'ArrowDown' );
	await page.keyboard.press( 'Enter' );
	await expect( pointField( page ) ).toHaveValue( /№2 / );
	await expect( price( page ) ).toContainText( '81.00' );

	await page.getByRole( 'button', { name: 'Place Order' } ).click();
	await page.waitForURL( /order-received/ );
	await expect( page.getByText( '№2 ' ).first() ).toBeVisible();
} );

test( 'classic checkout: order to a parcel locker', async ( { page } ) => {
	await fillCart( page );
	await page.goto( '/classic-checkout/' );
	await page.locator( '#billing_first_name' ).fill( CUSTOMER.first_name );
	await page.locator( '#billing_last_name' ).fill( CUSTOMER.last_name );
	await page.locator( '#billing_phone' ).fill( CUSTOMER.phone );
	await page.locator( '#billing_email' ).fill( CUSTOMER.email );

	await page.getByRole( 'button', { name: 'Place order' } ).click();
	await expect( page.locator( '.woocommerce-error, .wc-block-components-notice-banner.is-error' ).first() ).toContainText( 'Please choose a Nova Poshta branch' );

	await choosePoint( page, 'Одеса', 'Поштомат' );
	await expectAccessible( page, '.parcelpoint-picker' );
	await expect( price( page ) ).toContainText( '81.00' );

	await page.getByRole( 'button', { name: 'Place order' } ).click();
	await page.waitForURL( /order-received/ );
	await expect( page.getByText( 'Поштомат' ).first() ).toBeVisible();
} );

test( 'a parcel locker does not take a heavy parcel', async ( { page } ) => {
	await fillCart( page, 'dumbbell' );
	await page.goto( '/checkout/' );
	await cityField( page ).fill( 'Львів' );
	await options( page ).first().click();
	await expect( pointField( page ) ).toBeEnabled();
	await page.getByRole( 'radio', { name: 'Parcel lockers' } ).check();
	await pointField( page ).click();
	await expect( options( page ).first() ).toHaveAttribute( 'aria-disabled', 'true' );
	// Playwright does not click on disabled entries on its own.
	await options( page ).first().click( { force: true } );
	await expect( pointField( page ) ).toHaveValue( '' );
} );

test( 'an outage of the carrier does not stop an order', async ( { page, playwright, baseURL } ) => {
	await mock( '/_control', { mode: 'down' } );
	// Another city than in the other tests, so that no price is in the cache.
	const { id } = await placeOrder( playwright, baseURL, 'Полтава' );
	expect( id ).toBeGreaterThan( 0 );

	await fillCart( page );
	await page.goto( '/checkout/' );
	await choosePoint( page, 'Черкаси', '№1 ' );
	await expect( price( page ) ).toContainText( '85.00' );
} );
