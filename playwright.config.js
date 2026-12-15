import { defineConfig, devices } from '@playwright/test';

/**
 * Browser tests run against the wp-env site (`npm run env:start`). Keep this
 * suite small: only what PHPUnit cannot see (see "Test budget" in CODING_STANDARDS.md).
 */
export default defineConfig( {
	testDir: './tests/e2e',
	outputDir: './test-results',
	fullyParallel: false,
	workers: 1,
	forbidOnly: !! process.env.CI,
	retries: 0,
	reporter: process.env.CI ? [ [ 'list' ], [ 'html', { open: 'never' } ] ] : 'list',
	globalSetup: './tests/e2e/global-setup.js',
	use: {
		baseURL: process.env.WP_BASE_URL ?? 'http://localhost:8890',
		storageState: './test-results/.auth/admin.json',
		trace: 'retain-on-failure',
		screenshot: 'only-on-failure',
	},
	projects: [ { name: 'chromium', use: { ...devices[ 'Desktop Chrome' ] } } ],
} );
