import { AUTH, expect, expectAccessible, mock, placeOrder, test } from './support.js';

test.use( { storageState: AUTH } );

const openOrder = ( page, id ) => page.goto( `/wp-admin/admin.php?page=wc-orders&action=edit&id=${ id }` );
const panel = ( page ) => page.locator( '.parcelpoint-panel' );

/** Puts an unpaid order into a status that gets a label. New bank transfer orders are on hold, which is one. */
async function newOrder( { page, playwright, baseURL } ) {
	const order = await placeOrder( playwright, baseURL );
	await openOrder( page, order.id );
	return order;
}

test( 'a double click makes one label, and it can be printed', async ( { page, playwright, baseURL } ) => {
	await newOrder( { page, playwright, baseURL } );
	await expect( panel( page ).getByLabel( 'Weight, kg' ) ).toHaveValue( '0.3' );
	await expectAccessible( page, '.parcelpoint-panel' );

	await panel( page ).getByRole( 'button', { name: 'Create label' } ).dblclick();
	const print = panel( page ).getByRole( 'link', { name: 'Print label' } );
	await expect( print ).toBeVisible();

	const { labels } = await mock( '/_state' );
	expect( labels ).toHaveLength( 1 );
	await expect( panel( page ) ).toContainText( labels[ 0 ].IntDocNumber );

	const pdf = await page.request.get( await print.getAttribute( 'href' ) );
	expect( pdf.headers()[ 'content-type' ] ).toBe( 'application/pdf' );
	expect( ( await pdf.body() ).subarray( 0, 5 ).toString() ).toBe( '%PDF-' );
} );

test( 'a lost answer is found again instead of a second label', async ( { page, playwright, baseURL } ) => {
	await newOrder( { page, playwright, baseURL } );
	await mock( '/_control', { mode: 'lost', method: 'InternetDocumentGeneral.save' } );
	await panel( page ).getByRole( 'button', { name: 'Create label' } ).click();
	await expect( panel( page ) ).toContainText( 'the label may exist' );
	await mock( '/_control', { mode: 'ok' } );

	await panel( page ).getByRole( 'button', { name: 'Check now' } ).click();
	const { labels } = await mock( '/_state' );
	expect( labels ).toHaveLength( 1 );
	await expect( panel( page ) ).toContainText( labels[ 0 ].IntDocNumber );
} );

test( 'labels for several orders at once', async ( { page, playwright, baseURL } ) => {
	const first = await placeOrder( playwright, baseURL );
	const second = await placeOrder( playwright, baseURL );
	await page.goto( '/wp-admin/admin.php?page=wc-orders' );

	for ( const { id } of [ first, second ] ) {
		await page.locator( `input[name="id[]"][value="${ id }"]` ).check();
	}

	await page.locator( '#bulk-action-selector-top' ).selectOption( { label: 'Create Nova Poshta labels' } );
	await page.locator( '#doaction' ).click();
	await expect( page.getByText( '2 labels are being created' ) ).toBeVisible();
} );

test( 'the settings never show the key', async ( { page } ) => {
	const response = await page.goto( '/wp-admin/admin.php?page=wc-settings&tab=shipping&section=parcelpoint-settings' );
	expect( await response.text() ).not.toContain( 'parcelpointdemo0000000000000000' );
	await expect( page.getByLabel( 'API key' ) ).toHaveValue( 'Set in wp-config.php' );
	await expect( page.getByRole( 'combobox', { name: 'City or village' } ) ).toHaveValue( /Київ/ );
	await expectAccessible( page, '.parcelpoint-admin-picker' );
} );
