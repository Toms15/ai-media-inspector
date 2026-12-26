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

/**
 * The same image with a comment that names an AI tool: it needs a review.
 */
const NAMED = Buffer.concat( [ JPEG.subarray( 0, 2 ), Buffer.from( [ 0xff, 0xfe, 0x00, 0x0c ] ), Buffer.from( 'Midjourney' ), JPEG.subarray( 2 ) ] );

const isBatch = ( url ) => decodeURIComponent( url.href ).includes( 'imprinta/v1/scan/batch' );

let ids = [];
let nonce;

async function upload( request, name, data ) {
	const response = await request.post( '/?rest_route=/wp/v2/media', {
		headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'image/jpeg', 'Content-Disposition': `attachment; filename="${ name }"` },
		data,
	} );
	expect( response.ok() ).toBeTruthy();
	return ( await response.json() ).id;
}

test.beforeEach( async ( { request } ) => {
	nonce = await ( await request.get( '/wp-admin/admin-ajax.php?action=rest-nonce' ) ).text();
	// A scan left active by an earlier run would hide "Start scan".
	await request.post( '/?rest_route=/imprinta/v1/scan/cancel', { headers: { 'X-WP-Nonce': nonce } } );

	ids = [];
	for ( const name of [ 'imprinta-scan-1.jpg', 'imprinta-scan-2.jpg' ] ) {
		ids.push( await upload( request, name, JPEG ) );
	}
} );

test.afterEach( async ( { request } ) => {
	await request.post( '/?rest_route=/imprinta/v1/scan/cancel', { headers: { 'X-WP-Nonce': nonce } } );
	for ( const id of ids ) {
		await request.delete( `/?rest_route=/wp/v2/media/${ id }&force=true`, { headers: { 'X-WP-Nonce': nonce } } );
	}
} );

// One flow, by keyboard: start, pause during a batch, resume, and the final
// report. The first batch is held until Pause is pressed and limited to one
// image, so the scan cannot finish before the pause; no sleeps. After the
// first Resume one batch never reaches the server, the next one is refused.
test( 'library scan: start, pause and resume by keyboard', async ( { page } ) => {
	await page.goto( '/wp-admin/upload.php?page=imprinta-scan' );

	const root = page.locator( '[data-imprinta-scan]' );
	const message = root.getByRole( 'status' );
	const start = root.getByRole( 'button', { name: 'Start scan' } );
	const pause = root.getByRole( 'button', { name: 'Pause' } );
	const resume = root.getByRole( 'button', { name: 'Resume' } );
	await expect( root.getByRole( 'link', { name: 'Not analysed yet' } ) ).toHaveAttribute( 'href', /imprinta_status=not_scanned/ );
	await expect( resume ).toBeHidden();

	let release;
	const held = new Promise( ( resolve ) => {
		release = resolve;
	} );
	let batch = 0;
	await page.route( isBatch, async ( route ) => {
		batch++;
		if ( 2 === batch ) {
			return route.abort();
		}
		if ( 3 === batch ) {
			return route.fulfill( { status: 409, json: { message: 'Refused by the server.' } } );
		}
		if ( 3 < batch ) {
			return route.continue();
		}
		await held;
		const body = JSON.parse( route.request().postData() );
		await route.continue( { postData: JSON.stringify( { ...body, limit: 1 } ) } );
	} );

	await root.getByLabel( 'All images, including those already analysed' ).focus();
	await page.keyboard.press( 'Space' );
	await page.keyboard.press( 'Tab' );
	await expect( start ).toBeFocused();

	// Start never reaches the server: no scan to resume, so the message names Start scan.
	const isStart = ( url ) => decodeURIComponent( url.href ).includes( 'imprinta/v1/scan' );
	await page.route( isStart, ( route ) => route.abort(), { times: 1 } );
	await page.keyboard.press( 'Enter' );
	await expect( message ).toHaveText( 'The request failed: the server could not be reached or did not answer as expected. Press Start scan to try again.' );
	await expect( resume ).toBeHidden();
	await expect( start ).toBeFocused();
	await page.keyboard.press( 'Enter' );

	// Start is gone: focus moves to Pause, which waits for the batch under way.
	await expect( pause ).toBeFocused();
	await page.keyboard.press( 'Enter' );
	await expect( message ).toHaveText( 'Pausing after the current batch…' );
	await expect( pause ).toHaveAttribute( 'aria-disabled', 'true' );
	release();

	await expect( message ).toContainText( 'Scan paused. Examined 1 of' );
	await expect( resume ).toBeFocused();
	await expect( pause ).toBeHidden();
	await expect( root.locator( '[data-imprinta-job]' ) ).toContainText( 'Paused' );

	// The plugin's own message for a lost connection, the server's for a refusal.
	await page.keyboard.press( 'Enter' );
	await expect( message ).toHaveText( 'The request failed. The scan has stopped in this window; press Resume to go on.' );
	await expect( resume ).toBeFocused();
	await page.keyboard.press( 'Enter' );
	await expect( message ).toHaveText( 'Refused by the server.' );
	await expect( resume ).toBeFocused();

	await page.keyboard.press( 'Enter' );
	await expect( message ).toContainText( 'Scan complete.' );
	await expect( root.locator( '[data-imprinta-job]' ) ).toContainText( 'Final report' );
	await expect( root.locator( 'progress' ) ).toHaveAttribute( 'value', '100' );
	await expect( start ).toBeFocused();
} );

// The page is open while an image that needs a review arrives: once a scan
// ends, what needs attention lists it, and focus stays on the same link.
test( 'library scan: what needs attention is correct again when the scan ends', async ( { page, request } ) => {
	await page.goto( '/wp-admin/upload.php?page=imprinta-scan' );

	const root = page.locator( '[data-imprinta-scan]' );
	const attention = root.locator( '[data-imprinta-attention]' );
	const toReview = attention.getByRole( 'listitem' ).getByRole( 'link', { name: /to review$/ } );
	const before = ( await toReview.count() ) ? parseInt( await toReview.innerText(), 10 ) : 0;
	ids.push( await upload( request, 'imprinta-scan-named.jpg', NAMED ) );

	let release;
	const held = new Promise( ( resolve ) => {
		release = resolve;
	} );
	await page.route( isBatch, async ( route ) => {
		await held;
		await route.continue();
	} );

	await root.getByRole( 'button', { name: 'Start scan' } ).click();
	await expect( root.getByRole( 'button', { name: 'Pause' } ) ).toBeFocused();
	const row = root.getByRole( 'rowheader' ).getByRole( 'link', { name: 'Needs review' } );
	await row.focus();
	release();

	await expect( root.getByRole( 'status' ) ).toContainText( 'Scan complete.' );
	await expect( toReview ).toHaveText( `${ before + 1 } ${ before ? 'images' : 'image' } to review` );
	await expect( row ).toBeFocused();
} );
