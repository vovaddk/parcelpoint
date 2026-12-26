import { AUTH, expect, test } from './support.js';

test( 'the demo is ready, log in', async ( { page, request } ) => {
	// A shop that is still being set up already answers, some of the time with a redirect.
	await expect(
		async () => {
			const cities = await request.get( `/wp-json/parcelpoint/v1/cities?search=${ encodeURIComponent( 'Львів' ) }` );
			expect( await cities.json() ).not.toHaveLength( 0 );
			expect( ( await request.get( '/classic-checkout/', { maxRedirects: 0 } ) ).status() ).toBe( 200 );
		}
	).toPass( { timeout: test.info().timeout - 30_000 } );

	await page.goto( '/wp-login.php' );
	await page.getByLabel( 'Username or Email Address' ).fill( 'admin' );
	await page.getByLabel( 'Password', { exact: true } ).fill( 'password' );
	await page.getByRole( 'button', { name: 'Log In' } ).click();
	await expect( page.locator( '#wpadminbar' ) ).toBeVisible();
	await page.context().storageState( { path: AUTH } );
} );
