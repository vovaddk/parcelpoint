import { existsSync } from 'node:fs';
import { defineConfig, devices } from '@playwright/test';

// The same .env that the demo reads.
if ( existsSync( '.env' ) ) {
	process.loadEnvFile( '.env' );
}

const baseURL = `http://localhost:${ process.env.PARCELPOINT_PORT || 8089 }`;

export default defineConfig( {
	testDir: 'tests/e2e',
	// The tests change how the stand-in behaves, so they take turns.
	workers: 1,
	forbidOnly: !! process.env.CI,
	retries: 0,
	// WordPress in Playground answers in seconds instead of milliseconds on a GitHub runner.
	timeout: process.env.CI ? 300_000 : 120_000,
	expect: { timeout: process.env.CI ? 60_000 : 20_000 },
	reporter: process.env.CI ? [ [ 'list' ], [ 'html', { open: 'never' } ] ] : 'list',
	use: {
		baseURL,
		locale: 'en-US',
		actionTimeout: process.env.CI ? 60_000 : 20_000,
		trace: 'retain-on-failure',
	},
	webServer: {
		command: 'npm run demo',
		// The last page the demo creates, after WooCommerce and the plugin are active.
		url: `${ baseURL }/classic-checkout/`,
		reuseExistingServer: ! process.env.CI,
		timeout: 600_000,
	},
	projects: [
		{ name: 'setup', testMatch: 'setup.js' },
		{ name: 'chromium', testMatch: '*.spec.js', use: devices[ 'Desktop Chrome' ], dependencies: [ 'setup' ] },
		{ name: 'mobile', testMatch: 'checkout.spec.js', use: devices[ 'Pixel 7' ], dependencies: [ 'setup' ] },
		{ name: 'screenshots', testMatch: 'screenshots.js', use: devices[ 'Desktop Chrome' ], dependencies: [ 'setup' ] },
	],
} );
