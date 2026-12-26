import { test, expect } from '@playwright/test';

// Smoke test: the plugin is active and the admin loads without a PHP error.
test( 'the plugin is active', async ( { page } ) => {
	await page.goto( '/wp-admin/plugins.php' );
	const row = page.locator( 'tr[data-slug="imprinta-ai-image-provenance"]' );
	await expect( row ).toHaveClass( /\bactive\b/ );
} );
