import { test, expect } from '@playwright/test';

/**
 * A 1×1 JPEG with no metadata: SOI, a frame header, a scan and EOI.
 */
const JPEG = Buffer.from( [
	0xff, 0xd8,
	0xff, 0xc0, 0x00, 0x0b, 0x08, 0x00, 0x01, 0x00, 0x01, 0x01, 0x01, 0x11, 0x00,
	0xff, 0xda, 0x00, 0x02, 0x01, 0x02, 0x03,
	0xff, 0xd9,
] );

let id;
let nonce;

test.beforeEach( async ( { request } ) => {
	nonce = await ( await request.get( '/wp-admin/admin-ajax.php?action=rest-nonce' ) ).text();
	const response = await request.post( '/?rest_route=/wp/v2/media', {
		headers: {
			'X-WP-Nonce': nonce,
			'Content-Type': 'image/jpeg',
			'Content-Disposition': 'attachment; filename="aimi-e2e.jpg"',
		},
		data: JPEG,
	} );
	expect( response.ok() ).toBeTruthy();
	( { id } = await response.json() );
} );

test.afterEach( async ( { request } ) => {
	await request.delete( `/?rest_route=/wp/v2/media/${ id }&force=true`, { headers: { 'X-WP-Nonce': nonce } } );
} );

// One flow in the media modal, by keyboard only: analyse again, then declare.
test( 'media modal: analyse again and set the manual choice by keyboard', async ( { page } ) => {
	await page.goto( '/wp-admin/upload.php?mode=grid' );
	await page.locator( `.attachment[data-id="${ id }"]` ).focus();
	await page.keyboard.press( 'Enter' );

	const section = page.locator( '.media-modal [data-aimi-analysis]' );
	const message = section.getByRole( 'status' );
	const summary = section.locator( '[data-aimi-summary]' );
	await expect( summary ).toContainText( 'No marker found' );
	await expect( summary ).toContainText( 'declare it with the manual choice' );

	const rescan = section.getByRole( 'button', { name: 'Analyse again' } );
	await rescan.focus();
	await page.keyboard.press( 'Enter' );
	await expect( message ).toHaveText( 'Analysis updated. Status: No marker found.' );
	await expect( rescan ).toBeFocused();

	await page.keyboard.press( 'Shift+Tab' );
	await page.keyboard.press( 'Shift+Tab' );
	const choice = section.getByLabel( 'Manual choice' );
	await expect( choice ).toBeFocused();
	await page.keyboard.type( 'G' );
	await expect( choice ).toHaveValue( 'generated' );
	await expect( message ).toHaveText( 'Not saved yet: press Save choice.' );

	await page.keyboard.press( 'Tab' );
	const save = section.getByRole( 'button', { name: 'Save choice' } );
	await expect( save ).toBeFocused();
	await page.keyboard.press( 'Space' );

	await expect( message ).toHaveText( 'Manual choice saved. Status: Generated with AI.' );
	await expect( summary.locator( 'dd' ).first() ).toContainText( 'Generated with AI (manual choice by' );
	await expect( summary ).not.toContainText( 'declare it with the manual choice' );
	await expect( save ).toBeFocused();
} );
