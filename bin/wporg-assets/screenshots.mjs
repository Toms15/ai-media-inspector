/**
 * Takes the WordPress.org screenshots (.wordpress-org/screenshot-<n>.png)
 * against the wp-env site, in the order of the readme's == Screenshots ==.
 *
 * Usage: npm run env:start, then npm run screenshots
 *
 * It runs on this checkout's wp-env site only: WP-CLI and the browser reach
 * the same site, whose URL comes from WP-CLI (WP_BASE_URL is ignored). It
 * deletes the site's Media Library and posts, then uploads synthetic images:
 * pixels drawn here on a canvas (landscapes and patterns, no people), carrying
 * the metadata of a case of the fixture corpus (tests/corpus, written by
 * bin/build-corpus.php), spliced into the drawn file. While it runs the admin
 * is in English, the site is "Example Site" without avatars, the Label is on
 * for Image blocks and the theme is Twenty Twenty-Five; the language, title,
 * avatars, plugin settings and theme are put back at the end, also on failure.
 * Not run in CI.
 */

import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';
import { mkdir } from 'node:fs/promises';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { crc32 } from 'node:zlib';
import { chromium, request as http } from '@playwright/test';

const root = join( dirname( fileURLToPath( import.meta.url ) ), '../..' );
const out = join( root, '.wordpress-org' );

const VIEWPORT = { width: 1280, height: 800 };

// The corpus names its C2PA claim generator "Test Tool", which reads as a
// placeholder on a public page. The uploaded copies carry a made-up name of
// the same length instead, so every length around it stays valid; the corpus
// itself is not changed.
const TOOL = [ Buffer.from( 'Test Tool' ), Buffer.from( 'Fernquill' ) ];

// Site options the script changes, put back at the end.
const OPTIONS = [ 'WPLANG', 'blogname', 'show_avatars', 'imprinta_settings' ];

// Images, in upload order (the grid shows the newest first). Each has a name,
// a corpus case (or several of the same format) for its metadata and a scene for its pixels.
const IMAGES = [
	{ name: 'meadow-path.jpg', corpus: 'jpeg/xmp-digital-capture.jpg', scene: 'hills', palette: 0 },
	{ name: 'wave-study.png', corpus: 'png/comfyui-workflow-itxt.png', scene: 'waves', palette: 1 },
	{ name: 'night-market.jpg', corpus: 'jpeg/iptc-program-generator.jpg', scene: 'city', palette: 2 },
	{ name: 'rice-terraces.png', corpus: 'png/no-metadata.png', scene: 'terraces', palette: 3 },
	{ name: 'orchard-collage.png', corpus: 'png/c2pa-template-edited.png', scene: 'pattern', palette: 7 },
	{ name: 'glass-city.png', corpus: 'png/parameters-text.png', scene: 'city', palette: 9 },
	{ name: 'harbour-lights.jpg', corpus: [ 'jpeg/c2pa-app11-segments.jpg', 'jpeg/xmp-generated.jpg' ], scene: 'lake', palette: 10 },
	{ name: 'lake-morning.jpg', corpus: 'jpeg/c2pa-camera-capture.jpg', scene: 'lake', palette: 5 },
	{ name: 'paper-cranes.jpg', corpus: 'jpeg/no-metadata.jpg', scene: 'pattern', palette: 4 },
	{ name: 'canyon-render.jpg', corpus: 'jpeg/exif-software-generator.jpg', scene: 'mountains', palette: 6 },
	{ name: 'fern-study.jpg', corpus: 'jpeg/xmp-edited.jpg', scene: 'waves', palette: 8 },
	{ name: 'dunes-at-dusk.jpg', corpus: 'jpeg/xmp-generated.jpg', scene: 'mountains', palette: 11 },
];

/**
 * Runs WP-CLI in the wp-env cli container.
 *
 * @param {...string} args WP-CLI arguments.
 * @return {string} Its standard output.
 */
function wp( ...args ) {
	return execFileSync( 'npx', [ 'wp-env', 'run', 'cli', 'wp', ...args ], { cwd: root, encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'ignore' ] } ).trim();
}

/**
 * Reads a site option as JSON, or null when it does not exist.
 *
 * @param {string} name Option name.
 * @return {?string} Its value, JSON-encoded.
 */
function readOption( name ) {
	try {
		return wp( 'option', 'get', name, '--format=json' );
	} catch {
		return null;
	}
}

/**
 * Writes back a value read by readOption(), deleting the option if it did not exist.
 *
 * @param {string}  name  Option name.
 * @param {?string} value Its value, JSON-encoded.
 */
function restoreOption( name, value ) {
	if ( null === value ) {
		wp( 'option', 'delete', name );
	} else {
		wp( 'option', 'update', name, value, '--format=json' );
	}
}

/**
 * The admin's own language, or null when the user has none.
 *
 * @return {?string} The locale.
 */
function adminLocale() {
	try {
		return wp( 'user', 'meta', 'get', 'admin', 'locale' );
	} catch {
		return null;
	}
}

/**
 * A corpus file with the made-up tool name in place of "Test Tool".
 *
 * @param {string} path Path in tests/corpus.
 * @return {Buffer} Its bytes.
 */
function corpusFile( path ) {
	const bytes = Buffer.from( readFileSync( join( root, 'tests/corpus', path ) ) );
	for ( let at = bytes.indexOf( TOOL[ 0 ] ); at !== -1; at = bytes.indexOf( TOOL[ 0 ], at ) ) {
		TOOL[ 1 ].copy( bytes, at );
	}
	return bytes;
}

/**
 * The APPn and COM segments of a JPEG, up to its first frame or scan.
 *
 * @param {Buffer} jpeg A JPEG.
 * @return {Buffer[]} The segments, marker included.
 */
function jpegMetadata( jpeg ) {
	const segments = [];
	let offset = 2;
	while ( offset + 4 <= jpeg.length && jpeg[ offset ] === 0xff ) {
		const marker = jpeg[ offset + 1 ];
		const end = offset + 2 + jpeg.readUInt16BE( offset + 2 );
		if ( ( marker >= 0xe0 && marker <= 0xef ) || marker === 0xfe ) {
			segments.push( jpeg.subarray( offset, end ) );
		} else if ( marker >= 0xc0 ) {
			break;
		}
		offset = end;
	}
	return segments;
}

/**
 * The chunks of a PNG other than the image itself, with their CRC recomputed.
 *
 * @param {Buffer} png A PNG.
 * @return {Buffer[]} The chunks, length and CRC included.
 */
function pngMetadata( png ) {
	const chunks = [];
	for ( let offset = 8; offset + 12 <= png.length; ) {
		const end = offset + 12 + png.readUInt32BE( offset );
		if ( ! [ 'IHDR', 'PLTE', 'IDAT', 'IEND' ].includes( png.toString( 'latin1', offset + 4, offset + 8 ) ) ) {
			// A fresh CRC, in case corpusFile() changed the chunk.
			const chunk = Buffer.from( png.subarray( offset, end ) );
			chunk.writeUInt32BE( crc32( chunk.subarray( 4, chunk.length - 4 ) ), chunk.length - 4 );
			chunks.push( chunk );
		}
		offset = end;
	}
	return chunks;
}

/**
 * Puts the metadata of corpus files into a drawn image of the same format:
 * JPEG segments after the drawn file's APP0, PNG chunks after its IHDR.
 *
 * @param {Buffer}   drawn  The drawn image.
 * @param {Buffer[]} corpus The corpus files.
 * @return {Buffer} The drawn image with the corpus metadata.
 */
function splice( drawn, corpus ) {
	if ( drawn[ 0 ] === 0xff ) {
		const app0 = drawn[ 3 ] === 0xe0 ? 4 + drawn.readUInt16BE( 4 ) : 2;
		return Buffer.concat( [ drawn.subarray( 0, app0 ), ...corpus.flatMap( jpegMetadata ), drawn.subarray( app0 ) ] );
	}
	const ihdr = 8 + 12 + drawn.readUInt32BE( 8 );
	return Buffer.concat( [ drawn.subarray( 0, ihdr ), ...corpus.flatMap( pngMetadata ), drawn.subarray( ihdr ) ] );
}

/**
 * Draws a scene on a canvas in the page. Runs in the browser.
 *
 * @param {object} options         The scene.
 * @param {string} options.scene   Kind of scene.
 * @param {number} options.palette Index of its colours.
 * @param {string} options.type    MIME type of the result.
 * @return {string} A data URL.
 */
function draw( { scene, palette, type } ) {
	const palettes = [
		[ '#cfe6f2', '#9cc5a1', '#5d9b6b', '#2f6146', '#f4d58d' ],
		[ '#0f3b3d', '#2f7f78', '#6fb0a6', '#dfeeea', '#f0a92e' ],
		[ '#1b1f3b', '#3b3f72', '#f2a65a', '#f7d08a', '#e85d75' ],
		[ '#eef3d2', '#b7d37a', '#7fa650', '#4f7a3a', '#d9c27a' ],
		[ '#f6f3ec', '#e8b4a0', '#c9704f', '#3d5a80', '#98c1d9' ],
		[ '#fde8d0', '#9fc6d9', '#5b8fae', '#2e5470', '#f6b56b' ],
		[ '#fbe3c1', '#e7a361', '#c1663a', '#7c3626', '#f4cf8e' ],
		[ '#f3efe0', '#a8c686', '#e07a5f', '#3d405b', '#f2cc8f' ],
		[ '#e9f5db', '#87986a', '#718355', '#4a5a36', '#cfe1b9' ],
		[ '#dbe7f0', '#7a9cc6', '#4c6a92', '#1f2d4a', '#f0e6c8' ],
		[ '#14213d', '#2b3a67', '#fca311', '#e5e5e5', '#5c7aa8' ],
		[ '#ffd6a5', '#f4a261', '#e76f51', '#8c4a3c', '#ffe8c7' ],
	][ palette ];
	const [ sky, a, b, c, accent ] = palettes;
	const canvas = document.createElement( 'canvas' );
	canvas.width = 1200;
	canvas.height = 800;
	const g = canvas.getContext( '2d' );
	let seed = palette * 97 + 13;
	const random = () => ( ( seed = ( seed * 16807 ) % 2147483647 ) / 2147483647 );
	const ridge = ( base, height, color, steps ) => {
		g.fillStyle = color;
		g.beginPath();
		g.moveTo( 0, 800 );
		for ( let i = 0; i <= steps; i++ ) {
			g.lineTo( ( 1200 / steps ) * i, base - random() * height );
		}
		g.lineTo( 1200, 800 );
		g.fill();
	};
	const gradient = g.createLinearGradient( 0, 0, 0, 800 );
	gradient.addColorStop( 0, sky );
	gradient.addColorStop( 1, accent );
	g.fillStyle = gradient;
	g.fillRect( 0, 0, 1200, 800 );

	if ( scene === 'mountains' || scene === 'hills' ) {
		g.fillStyle = accent;
		g.beginPath();
		g.arc( 820, 220, 70, 0, Math.PI * 2 );
		g.fill();
		const steps = scene === 'hills' ? 5 : 9;
		ridge( 480, 220, a, steps );
		ridge( 580, 160, b, steps );
		ridge( 700, 110, c, steps );
	} else if ( scene === 'lake' ) {
		g.fillStyle = accent;
		g.beginPath();
		g.arc( 400, 300, 60, 0, Math.PI * 2 );
		g.fill();
		ridge( 440, 140, b, 8 );
		g.fillStyle = a;
		g.fillRect( 0, 440, 1200, 360 );
		g.fillStyle = sky;
		for ( let i = 0; i < 14; i++ ) {
			g.globalAlpha = 0.35;
			g.fillRect( 380 - i * 6 + random() * 20, 470 + i * 22, 40 + i * 12, 4 );
		}
		g.globalAlpha = 1;
	} else if ( scene === 'city' ) {
		for ( let layer = 0; layer < 3; layer++ ) {
			g.fillStyle = [ a, b, c ][ layer ];
			for ( let x = -20; x < 1200; x += 60 + random() * 50 ) {
				const height = 160 + random() * 260 - layer * 40;
				const width = 50 + random() * 60;
				g.fillRect( x, 800 - height - ( 2 - layer ) * 60, width, height + 200 );
				if ( layer === 2 ) {
					g.fillStyle = accent;
					for ( let y = 800 - height + 20; y < 780; y += 34 ) {
						if ( random() > 0.45 ) {
							g.fillRect( x + 10 + random() * ( width - 30 ), y, 10, 14 );
						}
					}
					g.fillStyle = c;
				}
			}
		}
	} else if ( scene === 'waves' ) {
		[ a, b, c, accent, a ].forEach( ( color, row ) => {
			g.strokeStyle = color;
			g.lineWidth = 34;
			for ( let line = 0; line < 3; line++ ) {
				g.beginPath();
				const y = 120 + row * 140 + line * 40;
				for ( let x = 0; x <= 1200; x += 20 ) {
					g.lineTo( x, y + Math.sin( x / 90 + row + line * 0.6 ) * 30 );
				}
				g.globalAlpha = 0.85;
				g.stroke();
			}
		} );
		g.globalAlpha = 1;
	} else if ( scene === 'terraces' ) {
		for ( let i = 0; i < 12; i++ ) {
			g.fillStyle = [ a, b, c ][ i % 3 ];
			g.beginPath();
			const y = 140 + i * 60;
			g.moveTo( 0, y );
			g.bezierCurveTo( 300, y - 80, 800, y + 80, 1200, y - 30 );
			g.lineTo( 1200, 800 );
			g.lineTo( 0, 800 );
			g.fill();
		}
	} else {
		for ( let x = 0; x < 1200; x += 100 ) {
			for ( let y = 0; y < 800; y += 100 ) {
				g.fillStyle = [ a, b, c, accent ][ Math.floor( random() * 4 ) ];
				const shape = Math.floor( random() * 3 );
				g.beginPath();
				if ( shape === 0 ) {
					g.arc( x + 50, y + 50, 40, 0, Math.PI * 2 );
				} else if ( shape === 1 ) {
					g.moveTo( x + 10, y + 90 );
					g.lineTo( x + 50, y + 10 );
					g.lineTo( x + 90, y + 90 );
				} else {
					g.rect( x + 14, y + 14, 72, 72 );
				}
				g.fill();
			}
		}
	}
	return canvas.toDataURL( type, 0.86 );
}

/**
 * Waits for the page's images to load, then saves a screenshot.
 *
 * @param {import('@playwright/test').Page} page       The page.
 * @param {number}                          number     Screenshot number.
 * @param {?object}                         [clip]     Area to keep.
 * @param {boolean}                         [fullPage] Whether to take the whole page, not only the viewport.
 *                                                     A clip is then in page coordinates.
 */
async function shoot( page, number, clip = null, fullPage = false ) {
	await page.waitForFunction( () => [ ...document.images ].every( ( image ) => image.complete ) );
	await page.mouse.move( 0, 0 );
	await page.evaluate( () => document.activeElement?.blur() );
	if ( fullPage ) {
		// A viewport as tall as the page, so the admin menu runs to the bottom.
		const height = await page.evaluate( () => document.documentElement.scrollHeight );
		await page.setViewportSize( { width: VIEWPORT.width, height } );
	}
	await page.screenshot( { path: join( out, `screenshot-${ number }.png` ), ...( clip ? { clip } : {} ) } );
	await page.setViewportSize( VIEWPORT );
	process.stdout.write( `Wrote .wordpress-org/screenshot-${ number }.png\n` );
}

/**
 * Opens the media modal of an attachment from the grid and shows its AI analysis.
 *
 * @param {import('@playwright/test').Page} page The page.
 * @param {number}                          id   Attachment ID.
 * @return {Promise<import('@playwright/test').Locator>} The AI analysis section.
 */
async function openModal( page, id ) {
	await page.goto( '/wp-admin/upload.php?mode=grid' );
	await page.locator( `.attachment[data-id="${ id }"]` ).click();
	const section = page.locator( '.media-modal [data-imprinta-analysis]' );
	await section.waitFor();
	return section;
}

// What the script changes, read first so the finally block can put it back.
const options = Object.fromEntries( OPTIONS.map( ( name ) => [ name, readOption( name ) ] ) );
const locale = adminLocale();
const theme = wp( 'theme', 'list', '--status=active', '--field=name' );
// The same site WP-CLI reaches: the wipe, the uploads and the browser never part.
const BASE = wp( 'option', 'get', 'siteurl' );

await mkdir( out, { recursive: true } );
let browser;
try {
	// The site: English admin, a neutral name, no avatars, the Label on Image
	// blocks, an empty Media Library, no posts left from an earlier run, and a
	// theme the Label was checked on.
	wp( 'option', 'update', 'WPLANG', '' );
	wp( 'option', 'update', 'blogname', 'Example Site' );
	wp( 'option', 'update', 'show_avatars', '0' );
	wp( 'user', 'meta', 'update', 'admin', 'locale', '' );
	wp( 'option', 'update', 'imprinta_settings', '{"auto_label":true}', '--format=json' );
	wp( 'theme', 'activate', 'twentytwentyfive' );
	for ( const type of [ 'attachment', 'post' ] ) {
		const ids = wp( 'post', 'list', `--post_type=${ type }`, '--post_status=any', '--format=ids' );
		if ( ids ) {
			wp( 'post', 'delete', ...ids.split( ' ' ), '--force' );
		}
	}

	browser = await chromium.launch();
	// Log in once, as the e2e suite does.
	const api = await http.newContext( { baseURL: BASE } );
	await api.get( '/wp-login.php' );
	await api.post( '/wp-login.php', { form: { log: 'admin', pwd: 'password', testcookie: '1', redirect_to: '/wp-admin/' } } );
	const context = await browser.newContext( { baseURL: BASE, viewport: VIEWPORT, storageState: await api.storageState() } );
	// Nothing leaves the local site (Gravatar, fonts, feeds).
	await context.route( ( url ) => url.origin !== new URL( BASE ).origin, ( route ) => route.abort() );
	const page = await context.newPage();
	const nonce = await ( await api.get( '/wp-admin/admin-ajax.php?action=rest-nonce' ) ).text();
	const headers = { 'X-WP-Nonce': nonce };
	await api.post( '/?rest_route=/imprinta/v1/scan/cancel', { headers } );

	// Draw and upload the images.
	await page.goto( '/wp-admin/' );
	const ids = {};
	const day = new Date().toISOString().slice( 0, 10 );
	for ( const [ index, { name, corpus, scene, palette } ] of IMAGES.entries() ) {
		const type = name.endsWith( '.png' ) ? 'image/png' : 'image/jpeg';
		const url = await page.evaluate( draw, { scene, palette, type } );
		const drawn = Buffer.from( url.slice( url.indexOf( ',' ) + 1 ), 'base64' );
		const data = splice( drawn, [ corpus ].flat().map( corpusFile ) );
		const response = await api.post( '/?rest_route=/wp/v2/media', {
			headers: { ...headers, 'Content-Type': type, 'Content-Disposition': `attachment; filename="${ name }"` },
			data,
		} );
		if ( ! response.ok() ) {
			throw new Error( `Uploading ${ name } failed (HTTP ${ response.status() }).` );
		}
		ids[ name ] = ( await response.json() ).id;
		// One minute apart, so the Library lists them in a stable order.
		const minute = String( index ).padStart( 2, '0' );
		await api.post( `/?rest_route=/wp/v2/media/${ ids[ name ] }`, { headers, data: { date: `${ day }T09:${ minute }:00` } } );
	}

	// 1. The grid, with the status icons.
	await page.goto( '/wp-admin/upload.php?mode=grid' );
	await page.locator( '[data-imprinta-grid-status]' ).first().waitFor();
	await shoot( page, 1 );

	// 2. The AI analysis section of an image that declares AI in both IPTC and C2PA.
	let section = await openModal( page, ids[ 'harbour-lights.jpg' ] );
	await section.locator( '[data-imprinta-technical] summary' ).click();
	await section.locator( '[data-imprinta-summary]' ).evaluate( ( summary ) => summary.scrollIntoView() );
	await shoot( page, 2 );

	// 3. A manual choice saved for an image with no marker.
	section = await openModal( page, ids[ 'paper-cranes.jpg' ] );
	await section.getByLabel( 'Manual choice' ).selectOption( 'edited' );
	await section.getByRole( 'button', { name: 'Save choice' } ).click();
	await section.getByRole( 'status' ).filter( { hasText: 'Manual choice saved' } ).waitFor();
	await section.locator( '[data-imprinta-summary]' ).scrollIntoViewIfNeeded();
	await shoot( page, 3 );

	// 4. The list view, with the status column and the status and provenance filters.
	await page.goto( '/wp-admin/upload.php?mode=list' );
	await shoot( page, 4 );

	// 5. Media > AI analysis: what needs attention, counts and a finished Library scan.
	await page.goto( '/wp-admin/upload.php?page=imprinta-scan' );
	const scan = page.locator( '[data-imprinta-scan]' );
	await scan.getByLabel( 'All images, including those already analysed' ).check();
	await scan.getByRole( 'button', { name: 'Start scan' } ).click();
	await scan.getByRole( 'status' ).filter( { hasText: 'Scan complete.' } ).waitFor();
	await page.evaluate( () => window.scrollTo( 0, 0 ) );
	await shoot( page, 5, null, true );

	// 6. The Label on an Image block, on the frontend.
	const post = wp(
		'post', 'create', '--post_type=post', '--post_status=publish', '--post_author=1', '--porcelain',
		'--post_title=Dunes at dusk',
		`--post_content=<!-- wp:paragraph --><p>An illustration made with an image generator for this article.</p><!-- /wp:paragraph --><!-- wp:image {"id":${ ids[ 'dunes-at-dusk.jpg' ] },"sizeSlug":"large"} --><figure class="wp-block-image size-large"><img src="${ wp( 'eval', `echo wp_get_attachment_image_url( ${ ids[ 'dunes-at-dusk.jpg' ] }, 'large' );` ) }" alt="Orange dunes under a low sun" class="wp-image-${ ids[ 'dunes-at-dusk.jpg' ] }"/></figure><!-- /wp:image -->`
	);
	await page.goto( `/?p=${ post }` );
	// The paragraph and the image, in page coordinates.
	const area = await page.locator( '.wp-block-post-content' ).evaluate( ( content ) => {
		const rect = content.getBoundingClientRect();
		return { top: rect.top + window.scrollY, height: rect.height };
	} );
	await shoot( page, 6, { x: 0, y: Math.max( 0, area.top - 48 ), width: VIEWPORT.width, height: area.height + 96 }, true );

	// 7. The How it works tab, from its top.
	await page.goto( '/wp-admin/upload.php?page=imprinta-scan&tab=how-it-works' );
	await page.locator( '#imprinta-how-markers' ).waitFor();
	await shoot( page, 7 );
} finally {
	await browser?.close();
	// Each step on its own, so one that fails does not keep the others from running.
	const steps = [
		...Object.entries( options ).map( ( [ name, value ] ) => () => restoreOption( name, value ) ),
		() => {
			// An empty locale may not be stored at all: delete only what is there.
			if ( null !== locale ) {
				wp( 'user', 'meta', 'update', 'admin', 'locale', locale );
			} else if ( null !== adminLocale() ) {
				wp( 'user', 'meta', 'delete', 'admin', 'locale' );
			}
		},
		() => wp( 'theme', 'activate', theme ),
	];
	for ( const step of steps ) {
		try {
			step();
		} catch ( error ) {
			process.stderr.write( `Could not put the site back: ${ error.message.split( '\n' )[ 0 ] }\n` );
			process.exitCode = 1;
		}
	}
}
