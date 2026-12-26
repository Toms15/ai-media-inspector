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
			'Content-Disposition': 'attachment; filename="imprinta-e2e.jpg"',
		},
		data: JPEG,
	} );
	expect( response.ok() ).toBeTruthy();
	( { id } = await response.json() );
} );

test.afterEach( async ( { request } ) => {
	await request.delete( `/?rest_route=/wp/v2/media/${ id }&force=true`, { headers: { 'X-WP-Nonce': nonce } } );
} );

// One flow in the media modal, by keyboard: pick a choice, analyse again
// without saving it, save it, then change it back and forth.
test( 'media modal: analyse again and set the manual choice by keyboard', async ( { page, request } ) => {
	await page.goto( '/wp-admin/upload.php?mode=grid' );
	await page.locator( `.attachment[data-id="${ id }"]` ).focus();
	await page.keyboard.press( 'Enter' );

	const section = page.locator( '.media-modal [data-imprinta-analysis]' );
	const message = section.getByRole( 'status' );
	const summary = section.locator( '[data-imprinta-summary]' );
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

	// Analysing again replaces every row and signal in place, here marked as
	// old, leaves the technical details open, keeps the unsaved choice and
	// records nothing.
	await summary.locator( 'details' ).evaluate( ( details ) => {
		details.open = true;
		details.closest( '[data-imprinta-summary]' ).querySelectorAll( 'dd, details > p' ).forEach( ( node ) => ( node.textContent = 'Old' ) );
	} );
	await page.keyboard.press( 'Tab' );
	await page.keyboard.press( 'Tab' );
	await expect( rescan ).toBeFocused();
	await page.keyboard.press( 'Enter' );
	await expect( message ).toHaveText( 'Analysis updated. Status: No marker found. Not saved yet: press Save choice.' );
	await expect( summary ).not.toContainText( 'Old' );
	await expect( summary ).toContainText( 'IPTC (Digital Source Type)' );
	await expect( summary.getByText( 'No signals found.' ) ).toBeVisible();
	await expect( rescan ).toBeFocused();
	await expect( choice ).toHaveValue( 'generated' );
	await expect( save ).not.toHaveAttribute( 'aria-disabled' );
	const stored = await request.get( `/?rest_route=/imprinta/v1/attachments/${ id }/analysis`, { headers: { 'X-WP-Nonce': nonce } } );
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

	// The plugin's own message for a lost connection, the server's for a refusal.
	const isRescan = ( url ) => decodeURIComponent( url.href ).includes( `imprinta/v1/attachments/${ id }/rescan` );
	await page.route( isRescan, ( route ) => route.abort(), { times: 1 } );
	await rescan.click();
	await expect( message ).toHaveText( 'The request failed. Try again.' );
	await page.route( isRescan, ( route ) => route.fulfill( { status: 403, json: { message: 'Refused by the server.' } } ), { times: 1 } );
	await rescan.click();
	await expect( message ).toHaveText( 'Refused by the server.' );
} );

// The grid badge: a declared image is marked and described for screen
// readers, the thumbnail still opens its details, and a saved choice
// changes the badge without a reload.
test( 'media grid: status badge follows the effective status', async ( { page, request } ) => {
	const declared = await request.post( `/?rest_route=/imprinta/v1/attachments/${ id }/manual-choice`, {
		headers: { 'X-WP-Nonce': nonce },
		data: { choice: 'generated' },
	} );
	expect( declared.ok() ).toBeTruthy();

	await page.goto( '/wp-admin/upload.php?mode=grid' );
	const thumbnail = page.locator( `.attachment[data-id="${ id }"]` );
	const badge = thumbnail.locator( '[data-imprinta-grid-status]' );
	await expect( badge ).toHaveAttribute( 'data-imprinta-grid-status', 'generated' );
	await expect( thumbnail ).toHaveAccessibleDescription( 'Generated with AI' );

	await thumbnail.click();
	const section = page.locator( '.media-modal [data-imprinta-analysis]' );
	await section.getByLabel( 'Manual choice' ).selectOption( 'edited' );
	await section.getByRole( 'button', { name: 'Save choice' } ).click();
	await expect( section.getByRole( 'status' ) ).toHaveText( 'Manual choice saved. Status: Edited with AI.' );
	await page.keyboard.press( 'Escape' );

	await expect( badge ).toHaveAttribute( 'data-imprinta-grid-status', 'edited' );
	await expect( thumbnail ).toHaveAccessibleDescription( 'Edited with AI' );

	await thumbnail.click();
	await section.getByLabel( 'Manual choice' ).selectOption( 'not_ai' );
	await section.getByRole( 'button', { name: 'Save choice' } ).click();
	await expect( section.getByRole( 'status' ) ).toHaveText( 'Manual choice saved. Status: Not AI (declared by a person).' );
	await page.keyboard.press( 'Escape' );

	await expect( badge ).toHaveCount( 0 );
	await expect( thumbnail ).not.toHaveAttribute( 'aria-describedby' );
} );

// The grid filters, by keyboard: a status the image does not have empties the
// grid of it, the one it has keeps it, and the two filters combine.
test( 'media grid: the AI filters narrow the grid', async ( { page, request } ) => {
	const declared = await request.post( `/?rest_route=/imprinta/v1/attachments/${ id }/manual-choice`, {
		headers: { 'X-WP-Nonce': nonce },
		data: { choice: 'not_ai' },
	} );
	expect( declared.ok() ).toBeTruthy();

	await page.goto( '/wp-admin/upload.php?mode=grid' );
	const thumbnail = page.locator( `.attachment[data-id="${ id }"]` );
	const status = page.getByLabel( 'Filter by AI analysis' );
	const provenance = page.getByLabel( 'Filter by provenance metadata' );
	await expect( thumbnail ).toBeVisible();

	await page.getByLabel( 'Filter by date' ).focus();
	await page.keyboard.press( 'Tab' );
	await expect( status ).toBeFocused();
	await page.keyboard.type( 'Generated' );
	await expect( status ).toHaveValue( 'generated' );
	await expect( thumbnail ).toHaveCount( 0 );

	await status.selectOption( 'not_ai' );
	await expect( thumbnail ).toBeVisible();
	await provenance.selectOption( 'iptc' );
	await expect( thumbnail ).toHaveCount( 0 );
	await provenance.selectOption( 'neither' );
	await expect( thumbnail ).toBeVisible();
} );

// Marker writing on a Marked copy: the origin, the AI system and the Label
// choice, the result announced in the live region with a link to the copy.
test( 'media modal: create a marked copy', async ( { page, request } ) => {
	await page.goto( '/wp-admin/upload.php?mode=grid' );
	await page.locator( `.attachment[data-id="${ id }"]` ).focus();
	await page.keyboard.press( 'Enter' );

	const section = page.locator( '.media-modal [data-imprinta-analysis]' );
	const form = section.getByRole( 'group', { name: 'Add an AI marker to the file' } );
	const create = form.getByRole( 'button', { name: 'Create a marked copy' } );
	await create.click();
	await expect( section.getByRole( 'status' ) ).toHaveText( 'Choose the origin first.' );
	await expect( form.getByLabel( 'Origin' ) ).toBeFocused();

	await form.getByLabel( 'Origin' ).selectOption( 'edited' );
	await form.getByLabel( 'AI system used (optional)' ).fill( 'Firefly' );
	await form.getByLabel( /Name the AI system in the Label/ ).check();
	await create.click();

	const status = section.getByRole( 'status' );
	await expect( status ).toContainText( 'A marked copy was created in the Media Library. This image was not changed.' );
	const href = await status.getByRole( 'link', { name: 'Open the marked copy' } ).getAttribute( 'href' );
	const copy = Number( new URL( href ).searchParams.get( 'post' ) );
	expect( copy ).toBeGreaterThan( id );

	const analysis = await request.get( `/?rest_route=/imprinta/v1/attachments/${ copy }/analysis`, { headers: { 'X-WP-Nonce': nonce } } );
	expect( ( await analysis.json() ).detected_status ).toBe( 'edited' );
	await request.delete( `/?rest_route=/wp/v2/media/${ copy }&force=true`, { headers: { 'X-WP-Nonce': nonce } } );
} );
