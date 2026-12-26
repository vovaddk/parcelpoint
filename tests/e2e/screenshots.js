import { AUTH, CUSTOMER, choosePoint, cityField, expect, fillCart, mock, options, placeOrder, pointField, test } from './support.js';

// Pictures for the README: npm run screenshots
const save = ( target, name, options_ = {} ) => target.screenshot( { path: `docs/${ name }.png`, animations: 'disabled', ...options_ } );

test.use( { viewport: { width: 1200, height: 900 } } );

test( 'Checkout block', async ( { page } ) => {
	await fillCart( page );
	await page.goto( '/checkout/' );
	await page.getByLabel( 'Email address' ).fill( CUSTOMER.email );
	await page.getByLabel( 'First name' ).fill( CUSTOMER.first_name );
	await page.getByLabel( 'Last name' ).fill( CUSTOMER.last_name );
	await page.getByLabel( 'Phone' ).fill( CUSTOMER.phone );
	await cityField( page ).fill( 'Lviv' );
	await options( page ).first().click();
	await expect( page.getByText( '81.00' ).first() ).toBeVisible();
	await pointField( page ).click();
	await expect( options( page ).nth( 3 ) ).toBeVisible();
	await page.keyboard.press( 'ArrowDown' );
	await page.locator( '.parcelpoint-picker' ).evaluate( ( element ) => element.scrollIntoView( { block: 'center' } ) );
	await save( page, 'checkout-block' );
} );

test( 'classic checkout on a phone', async ( { page } ) => {
	await page.setViewportSize( { width: 390, height: 844 } );
	await fillCart( page );
	await page.goto( '/classic-checkout/' );
	await choosePoint( page, 'Одеса', 'Поштомат' );
	await expect( page.locator( '.woocommerce-shipping-totals' ) ).toContainText( '81.00' );
	await page.locator( '.parcelpoint-picker' ).evaluate( ( element ) => element.scrollIntoView( { block: 'center' } ) );
	await save( page, 'checkout-classic-phone' );
} );

test.describe( 'admin', () => {
	test.use( { storageState: AUTH } );

	test( 'order and settings', async ( { page, playwright, baseURL } ) => {
		const { id } = await placeOrder( playwright, baseURL );
		await page.goto( `/wp-admin/admin.php?page=wc-orders&action=edit&id=${ id }` );
		const panel = page.locator( '.postbox', { has: page.locator( '.parcelpoint-panel' ) } );
		await expect( pointField( page ) ).toHaveValue( /№/ );
		await save( panel, 'label-form' );
		await panel.getByRole( 'button', { name: 'Create label' } ).click();
		await expect( panel.getByRole( 'link', { name: 'Print label' } ) ).toBeVisible();
		await save( panel, 'label' );

		await mock( '/_reset', {} );
		await page.goto( '/wp-admin/admin.php?page=wc-settings&tab=shipping&section=parcelpoint-settings' );
		await expect( cityField( page ) ).toHaveValue( /Київ/ );
		await save( page, 'settings', { fullPage: true } );
	} );
} );
