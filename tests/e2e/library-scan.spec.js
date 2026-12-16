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

const isBatch = ( url ) => decodeURIComponent( url.href ).includes( 'aimi/v1/scan/batch' );

let ids = [];
let nonce;

test.beforeEach( async ( { request } ) => {
	nonce = await ( await request.get( '/wp-admin/admin-ajax.php?action=rest-nonce' ) ).text();
	// A scan left active by an earlier run would hide "Start scan".
	await request.post( '/?rest_route=/aimi/v1/scan/cancel', { headers: { 'X-WP-Nonce': nonce } } );

	ids = [];
	for ( const name of [ 'aimi-scan-1.jpg', 'aimi-scan-2.jpg' ] ) {
		const response = await request.post( '/?rest_route=/wp/v2/media', {
			headers: { 'X-WP-Nonce': nonce, 'Content-Type': 'image/jpeg', 'Content-Disposition': `attachment; filename="${ name }"` },
			data: JPEG,
		} );
		expect( response.ok() ).toBeTruthy();
		ids.push( ( await response.json() ).id );
	}
} );

test.afterEach( async ( { request } ) => {
	await request.post( '/?rest_route=/aimi/v1/scan/cancel', { headers: { 'X-WP-Nonce': nonce } } );
	for ( const id of ids ) {
		await request.delete( `/?rest_route=/wp/v2/media/${ id }&force=true`, { headers: { 'X-WP-Nonce': nonce } } );
	}
} );

// One flow, by keyboard: start, pause during a batch, resume, and the final
// report. The first batch is held until Pause is pressed and limited to one
// image, so the scan cannot finish before the pause; no sleeps.
test( 'library scan: start, pause and resume by keyboard', async ( { page } ) => {
	await page.goto( '/wp-admin/upload.php?page=aimi-scan' );

	const root = page.locator( '[data-aimi-scan]' );
	const message = root.getByRole( 'status' );
	const start = root.getByRole( 'button', { name: 'Start scan' } );
	const pause = root.getByRole( 'button', { name: 'Pause' } );
	const resume = root.getByRole( 'button', { name: 'Resume' } );
	await expect( root.getByRole( 'link', { name: 'Not analysed yet' } ) ).toHaveAttribute( 'href', /aimi_status=not_scanned/ );
	await expect( resume ).toBeHidden();

	let release;
	const held = new Promise( ( resolve ) => {
		release = resolve;
	} );
	let first = true;
	await page.route( isBatch, async ( route ) => {
		if ( ! first ) {
			return route.continue();
		}
		first = false;
		await held;
		const body = JSON.parse( route.request().postData() );
		await route.continue( { postData: JSON.stringify( { ...body, limit: 1 } ) } );
	} );

	await root.getByLabel( 'All images, including those already analysed' ).focus();
	await page.keyboard.press( 'Space' );
	await page.keyboard.press( 'Tab' );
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
	await expect( root.locator( '[data-aimi-job]' ) ).toContainText( 'Paused' );

	await page.keyboard.press( 'Enter' );
	await expect( message ).toContainText( 'Scan complete.' );
	await expect( root.locator( '[data-aimi-job]' ) ).toContainText( 'Final report' );
	await expect( root.locator( 'progress' ) ).toHaveAttribute( 'value', '100' );
	await expect( start ).toBeFocused();
} );
