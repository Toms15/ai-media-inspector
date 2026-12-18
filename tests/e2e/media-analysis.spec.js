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
let copyId;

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
	if ( copyId ) {
		await request.delete( `/?rest_route=/wp/v2/media/${ copyId }&force=true`, { headers: { 'X-WP-Nonce': nonce } } );
		copyId = null;
	}
	await request.delete( `/?rest_route=/wp/v2/media/${ id }&force=true`, { headers: { 'X-WP-Nonce': nonce } } );
} );

// One flow in the media modal, by keyboard: pick a choice, analyse again
// without saving it, save it, then change it back and forth.
test( 'media modal: analyse again and set the manual choice by keyboard', async ( { page, request } ) => {
	await page.goto( '/wp-admin/upload.php?mode=grid' );
	await page.locator( `.attachment[data-id="${ id }"]` ).focus();
	await page.keyboard.press( 'Enter' );

	const section = page.locator( '.media-modal [data-aimi-analysis]' );
	const message = section.getByRole( 'status' );
	const summary = section.locator( '[data-aimi-summary]' );
	const choice = section.getByLabel( 'Manual choice' );
	const save = section.getByRole( 'button', { name: 'Save choice' } );
	const rescan = section.getByRole( 'button', { name: 'Analyse again' } );
	await expect( summary ).toContainText( 'No marker found' );
	await expect( summary ).toContainText( 'declare it with the manual choice' );
	await expect( save ).toHaveAttribute( 'aria-disabled', 'true' );

	await choice.focus();
	await page.keyboard.type( 'G' );
	await expect( choice ).toHaveValue( 'generated' );
	await expect( message ).toHaveText( 'Not saved yet: press Save choice.' );
	await expect( save ).not.toHaveAttribute( 'aria-disabled' );

	// Analysing again keeps the unsaved choice and records nothing.
	await page.keyboard.press( 'Tab' );
	await page.keyboard.press( 'Tab' );
	await expect( rescan ).toBeFocused();
	await page.keyboard.press( 'Enter' );
	await expect( message ).toHaveText( 'Analysis updated. Status: No marker found. Not saved yet: press Save choice.' );
	await expect( rescan ).toBeFocused();
	await expect( choice ).toHaveValue( 'generated' );
	await expect( save ).not.toHaveAttribute( 'aria-disabled' );
	const stored = await request.get( `/?rest_route=/aimi/v1/attachments/${ id }/analysis`, { headers: { 'X-WP-Nonce': nonce } } );
	expect( ( await stored.json() ).manual_choice.choice ).toBe( 'auto' );

	await page.keyboard.press( 'Shift+Tab' );
	await expect( save ).toBeFocused();
	await page.keyboard.press( 'Space' );
	await expect( message ).toHaveText( 'Manual choice saved. Status: Generated with AI.' );
	await expect( summary.locator( 'dd' ).first() ).toContainText( 'Generated with AI (manual choice by' );
	await expect( summary ).not.toContainText( 'declare it with the manual choice' );
	await expect( save ).toBeFocused();
	await expect( save ).toHaveAttribute( 'aria-disabled', 'true' );

	// Available while the select differs from the stored choice, not when it is back to it.
	await choice.selectOption( 'auto' );
	await expect( save ).not.toHaveAttribute( 'aria-disabled' );
	await choice.selectOption( 'generated' );
	await expect( save ).toHaveAttribute( 'aria-disabled', 'true' );
} );

// The grid badge: a declared image is marked and described for screen
// readers, the thumbnail still opens its details, and a saved choice
// changes the badge without a reload.
test( 'media grid: status badge follows the effective status', async ( { page, request } ) => {
	const declared = await request.post( `/?rest_route=/aimi/v1/attachments/${ id }/manual-choice`, {
		headers: { 'X-WP-Nonce': nonce },
		data: { choice: 'generated' },
	} );
	expect( declared.ok() ).toBeTruthy();

	await page.goto( '/wp-admin/upload.php?mode=grid' );
	const thumbnail = page.locator( `.attachment[data-id="${ id }"]` );
	const badge = thumbnail.locator( '[data-aimi-grid-status]' );
	await expect( badge ).toHaveAttribute( 'data-aimi-grid-status', 'generated' );
	await expect( thumbnail ).toHaveAccessibleDescription( 'Generated with AI' );

	await thumbnail.click();
	const section = page.locator( '.media-modal [data-aimi-analysis]' );
	await section.getByLabel( 'Manual choice' ).selectOption( 'edited' );
	await section.getByRole( 'button', { name: 'Save choice' } ).click();
	await expect( section.getByRole( 'status' ) ).toHaveText( 'Manual choice saved. Status: Edited with AI.' );
	await page.keyboard.press( 'Escape' );

	await expect( badge ).toHaveAttribute( 'data-aimi-grid-status', 'edited' );
	await expect( thumbnail ).toHaveAccessibleDescription( 'Edited with AI' );

	await thumbnail.click();
	await section.getByLabel( 'Manual choice' ).selectOption( 'not_ai' );
	await section.getByRole( 'button', { name: 'Save choice' } ).click();
	await expect( section.getByRole( 'status' ) ).toHaveText( 'Manual choice saved. Status: Not AI (declared by a person).' );
	await page.keyboard.press( 'Escape' );

	await expect( badge ).toHaveCount( 0 );
	await expect( thumbnail ).not.toHaveAttribute( 'aria-describedby' );
} );

test( 'media modal: create a marked copy and open it in the Media Library', async ( { page, request } ) => {
	await page.goto( '/wp-admin/upload.php?mode=grid' );
	await page.locator( `.attachment[data-id="${ id }"]` ).focus();
	await page.keyboard.press( 'Enter' );

	const section = page.locator( '.media-modal [data-aimi-analysis]' );
	await section.getByLabel( 'Origin for the new copy' ).selectOption( 'edited' );
	await section.getByLabel( 'AI system used (optional)' ).fill( 'ChatGPT' );
	await section.getByLabel( 'Show the plugin’s AI label for this copy where enabled' ).check();
	await section.getByRole( 'button', { name: 'Create IPTC copy in Media Library' } ).click();

	const status = section.getByRole( 'status' );
	await expect( status ).toContainText( 'A new Media Library copy was created with IPTC metadata.' );
	const open = status.getByRole( 'link', { name: 'Open the new copy' } );
	const href = await open.getAttribute( 'href' );
	copyId = Number( href.match( /post=(\d+)/ )[ 1 ] );

	const response = await request.get( `/?rest_route=/wp/v2/media/${ copyId }`, { headers: { 'X-WP-Nonce': nonce } } );
	expect( response.ok() ).toBeTruthy();
	const media = await response.json();
	const image = await request.get( media.source_url );
	const bytes = await image.body();
	expect( bytes.includes( Buffer.from( 'compositeWithTrainedAlgorithmicMedia' ) ) ).toBeTruthy();
	expect( bytes.includes( Buffer.from( 'AISystemUsed' ) ) ).toBeTruthy();
} );
