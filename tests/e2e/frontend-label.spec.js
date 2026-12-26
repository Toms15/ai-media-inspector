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

const created = [];
let headers;

test.afterEach( async ( { page, request } ) => {
	for ( const path of created.splice( 0 ).reverse() ) {
		await request.delete( `/?rest_route=${ path }&force=true`, { headers } );
	}
	await saveLabelSettings( page, false );
} );

/**
 * Turns the two automatic labels on or off in the Settings tab.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @param {boolean}                         on   Whether to turn them on.
 */
async function saveLabelSettings( page, on ) {
	await page.goto( '/wp-admin/upload.php?page=imprinta-scan&tab=settings' );
	await page.getByRole( 'checkbox', { name: 'Add the label to images in content' } ).setChecked( on );
	await page.getByRole( 'checkbox', { name: 'Add the label to featured images' } ).setChecked( on );
	await page.getByRole( 'button', { name: 'Save Changes' } ).click();
	await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();
}

// What a screen reader gets: the browser resolves each aria-describedby to
// the Label's text, on a featured image, a classic image and a linked one.
test( 'frontend: featured and classic images are described by their label', async ( { page, request } ) => {
	headers = { 'X-WP-Nonce': await ( await request.get( '/wp-admin/admin-ajax.php?action=rest-nonce' ) ).text() };
	const create = async ( path, options ) => {
		const response = await request.post( `/?rest_route=${ path }`, { ...options, headers: { ...headers, ...options.headers } } );
		expect( response.ok() ).toBeTruthy();
		return response.json();
	};

	const media = await create( '/wp/v2/media', {
		headers: { 'Content-Type': 'image/jpeg', 'Content-Disposition': 'attachment; filename="imprinta-label.jpg"' },
		data: JPEG,
	} );
	created.push( `/wp/v2/media/${ media.id }` );
	await create( `/imprinta/v1/attachments/${ media.id }/manual-choice`, { data: { choice: 'generated' } } );
	await saveLabelSettings( page, true );

	const image = ( alt ) => `<img class="size-full wp-image-${ media.id }" src="${ media.source_url }" alt="${ alt }" width="300" height="200" />`;
	const post = await create( '/wp/v2/posts', {
		data: {
			title: 'Labels',
			status: 'publish',
			featured_media: media.id,
			content: `${ image( 'Plain' ) }\n\n<a href="https://example.com/">${ image( 'Linked' ) }</a>`,
		},
	} );
	created.push( `/wp/v2/posts/${ post.id }` );

	await page.goto( post.link );
	await expect( page.getByRole( 'img', { name: 'Plain' } ) ).toHaveAccessibleDescription( 'Generated with AI' );
	await expect( page.getByRole( 'link', { name: 'Linked', exact: true } ) ).toHaveAccessibleDescription( 'Generated with AI' );
	await expect( page.locator( 'img.wp-post-image' ) ).toHaveAccessibleDescription( 'Generated with AI' );
	await expect( page.locator( '.imprinta-label' ) ).toHaveCount( 3 );
} );
