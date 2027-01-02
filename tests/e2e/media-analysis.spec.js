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

// A field another plugin adds: sent with the choice, in the modal and on the
// edit screen. A refusal keeps the choice and the text, a changed field alone
// can be saved, and Enter saves instead of submitting the edit form.
test.describe( 'with a field added by another plugin', () => {
	const plugin = ( request, status ) =>
		request.post( '/?rest_route=/wp/v2/plugins/imprinta-e2e-added-fields/added-fields-plugin', {
			headers: { 'X-WP-Nonce': nonce },
			data: { status },
		} );

	test.beforeEach( async ( { request } ) => {
		expect( ( await plugin( request, 'active' ) ).ok() ).toBeTruthy();
	} );

	test.afterEach( async ( { request } ) => {
		expect( ( await plugin( request, 'inactive' ) ).ok() ).toBeTruthy();
	} );

	test( 'the field goes with the manual choice, by keyboard', async ( { page } ) => {
		await page.goto( '/wp-admin/upload.php?mode=grid' );
		await page.locator( `.attachment[data-id="${ id }"]` ).focus();
		await page.keyboard.press( 'Enter' );

		const section = page.locator( '[data-imprinta-analysis]' );
		const message = section.getByRole( 'status' );
		const choice = section.getByLabel( 'Manual choice' );
		const reason = section.getByLabel( 'Reason' );
		const save = section.getByRole( 'button', { name: 'Save choice' } );

		await choice.focus();
		await page.keyboard.type( 'Not' );
		await expect( choice ).toHaveValue( 'not_ai' );
		await page.keyboard.press( 'Tab' );
		await page.keyboard.press( 'Tab' );
		await expect( reason ).toBeFocused();
		await page.keyboard.press( 'Tab' );
		await expect( save ).toBeFocused();
		await page.keyboard.press( 'Enter' );
		await expect( message ).toHaveText( 'Say why this image is not AI.' );
		await expect( choice ).toHaveValue( 'not_ai' );
		await expect( save ).not.toHaveAttribute( 'aria-disabled' );

		// The refusal stays readable while the person answers it.
		await page.keyboard.press( 'Shift+Tab' );
		await page.keyboard.type( 'Shot on film' );
		await expect( message ).toHaveText( 'Say why this image is not AI.' );
		await page.keyboard.press( 'Tab' );
		await page.keyboard.press( 'Enter' );
		await expect( message ).toHaveText( 'Manual choice saved. Status: Not AI (declared by a person).' );
		await expect( section ).toContainText( 'Last reason: Shot on film' );
		await expect( save ).toHaveAttribute( 'aria-disabled', 'true' );

		// The modal draws the section again from the library's data: it shows what was saved.
		await page.keyboard.press( 'Escape' );
		await expect( section ).toBeHidden();
		await page.locator( `.attachment[data-id="${ id }"]` ).click();
		await expect( choice ).toHaveValue( 'not_ai' );
		await expect( reason ).toHaveValue( 'Shot on film' );
		await expect( section.getByLabel( 'Notes' ) ).toHaveValue( '\nAfter a blank line' );
		await expect( section ).toContainText( 'Not AI (declared by a person)' );
		await choice.selectOption( 'auto' );
		await choice.selectOption( 'not_ai' );
		await expect( save ).toHaveAttribute( 'aria-disabled', 'true' );

		await page.goto( `/wp-admin/post.php?post=${ id }&action=edit` );
		await expect( save ).toHaveAttribute( 'aria-disabled', 'true' );

		// A hidden field set by a picker's script, which fires no event, is a change like any other.
		const picked = section.locator( '[data-imprinta-context="e2e_picked"]' );
		await picked.evaluate( ( field ) => ( field.value = '2' ) );
		await expect( message ).toHaveText( 'Not saved yet: press Save choice.' );
		await expect( save ).not.toHaveAttribute( 'aria-disabled' );
		await section.getByRole( 'button', { name: 'Analyse again' } ).click();
		await expect( message ).toContainText( 'Analysis updated.' );
		await expect( message ).toContainText( 'Not saved yet: press Save choice.' );
		await expect( picked ).toHaveValue( '2' );
		await picked.evaluate( ( field ) => ( field.value = '1' ) );
		await expect( save ).toHaveAttribute( 'aria-disabled', 'true' );

		await reason.fill( 'My own photo' );
		await expect( message ).toHaveText( 'Not saved yet: press Save choice.' );
		await section.getByRole( 'button', { name: 'Analyse again' } ).click();
		await expect( message ).toContainText( 'Not saved yet: press Save choice.' );
		await expect( reason ).toHaveValue( 'My own photo' );
		await reason.focus();

		// A field that uses Enter itself keeps it ("Working…" would show at once).
		await reason.evaluate( ( field ) => field.addEventListener( 'keydown', ( event ) => event.preventDefault(), { once: true } ) );
		await page.keyboard.press( 'Enter' );
		expect( await message.textContent() ).toContain( 'Not saved yet: press Save choice.' );
		await page.keyboard.press( 'Enter' );
		await expect( message ).toHaveText( 'Manual choice saved. Status: Not AI (declared by a person).' );
		await expect( section ).toContainText( 'Last reason: My own photo' );
		await expect( reason ).toBeFocused();
		await expect( save ).toHaveAttribute( 'aria-disabled', 'true' );

		// What each kind of control sends: no lists or empty numbers, which the server refuses.
		const sent = await page.evaluate( async () => {
			const { addedValues } = await import( document.querySelector( 'script[type="module"][src*="media-analysis.js"]' ).src );
			const fields = document.createElement( 'div' );
			fields.innerHTML = `
				<input type="checkbox" data-imprinta-context="on" checked><input type="checkbox" data-imprinta-context="off">
				<input type="radio" name="e2e" value="a" data-imprinta-context="radio"><input type="radio" name="e2e" value="b" data-imprinta-context="radio" checked>
				<input type="number" value="1.5" data-imprinta-context="number"><input type="number" data-imprinta-context="empty_number">
				<select multiple data-imprinta-context="many"><option selected>x</option><option>y</option><option selected>z</option></select>
				<textarea data-imprinta-context="text"></textarea><input value="no" data-imprinta-context="disabled" disabled><input value="no">`;

			return addedValues( fields );
		} );
		expect( sent ).toEqual( { on: true, off: false, radio: 'b', number: 1.5, many: 'x,z', text: '' } );
	} );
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

	// The section drawn again proposes the origin of the stored choice, or none.
	const origin = section.getByLabel( 'Origin' );
	await thumbnail.click();
	await expect( origin ).toHaveValue( 'edited' );
	await section.getByLabel( 'Manual choice' ).selectOption( 'auto' );
	await section.getByRole( 'button', { name: 'Save choice' } ).click();
	await expect( section.getByRole( 'status' ) ).toHaveText( 'Manual choice saved. Status: No marker found.' );
	await page.keyboard.press( 'Escape' );
	await thumbnail.click();
	await expect( origin.locator( 'option:checked' ) ).toHaveText( 'Choose an origin' );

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
