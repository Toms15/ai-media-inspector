/**
 * Renders the WordPress.org icon and banners from the SVG sources in this
 * folder into .wordpress-org/, at their exact sizes, with Playwright's Chromium.
 *
 * Usage: npm run wporg-assets
 *
 * Every <text> of a source is drawn with lettering.mjs, so a re-render gives the
 * same PNGs on any machine with the same Chromium. The banners, opaque and
 * mostly flat colour, are then reduced to a 256-colour palette with ImageMagick
 * (`magick`, needed on the PATH); the icons keep full alpha for their rounded
 * corners. Not run in CI.
 */

import { execFileSync } from 'node:child_process';
import { mkdir, readFile, writeFile } from 'node:fs/promises';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from '@playwright/test';
import { lettering } from './lettering.mjs';

const here = dirname( fileURLToPath( import.meta.url ) );
const out = join( here, '../../.wordpress-org' );

const RENDERS = [
	{ source: 'icon.svg', file: 'icon-256x256.png', width: 256, height: 256, palette: false },
	{ source: 'icon.svg', file: 'icon-128x128.png', width: 128, height: 128, palette: false },
	{ source: 'banner.svg', file: 'banner-1544x500.png', width: 1544, height: 500, palette: true },
	{ source: 'banner.svg', file: 'banner-772x250.png', width: 772, height: 250, palette: true },
];

/**
 * Turns a source into the SVG that is published or rendered: no comments, no
 * font-dependent text, and the requested size on the root element.
 *
 * @param {string} svg    The source.
 * @param {number} width  Rendered width.
 * @param {number} height Rendered height.
 * @return {string} The SVG.
 */
function prepare( svg, width, height ) {
	return svg
		.replace( /<!--[\s\S]*?-->\s*/g, '' )
		.replace( / font-family="[^"]*"/g, '' )
		.replace( /<text ([^>]*)>([^<]*)<\/text>/g, ( match, attributes, text ) => lettering( text, textOptions( attributes ) ) )
		.replace( /<svg ([^>]*?)width="\d+" height="\d+"/, `<svg $1width="${ width }" height="${ height }"` );
}

/**
 * Reads the placement of a source <text> element.
 *
 * @param {string} attributes The element's attributes.
 * @return {object} Options for lettering().
 */
function textOptions( attributes ) {
	const value = ( name ) => attributes.match( new RegExp( `(?:^|\\s)${ name }="([^"]*)"` ) )?.[ 1 ];
	return {
		x: Number( value( 'x' ) ),
		y: Number( value( 'y' ) ),
		size: Number( value( 'font-size' ) ),
		bold: value( 'font-weight' ) === '700',
		anchor: value( 'text-anchor' ) === 'end' ? 'end' : 'start',
		fill: value( 'fill' ),
	};
}

await mkdir( out, { recursive: true } );

const icon = await readFile( join( here, 'icon.svg' ), 'utf8' );
await writeFile( join( out, 'icon.svg' ), prepare( icon, 256, 256 ) );

const browser = await chromium.launch();
try {
	for ( const { source, file, width, height, palette } of RENDERS ) {
		const svg = prepare( await readFile( join( here, source ), 'utf8' ), width, height );
		const page = await browser.newPage( { viewport: { width, height }, deviceScaleFactor: 1 } );
		await page.setContent( `<!DOCTYPE html><html><body style="margin:0;background:transparent">${ svg }</body></html>` );
		await page.locator( 'svg' ).first().screenshot( { path: join( out, file ), omitBackground: true } );
		await page.close();
		if ( palette ) {
			const path = join( out, file );
			execFileSync( 'magick', [ path, '-strip', '+dither', '-colors', '256', '-define', 'png:exclude-chunks=date,time', `PNG8:${ path }` ] );
		}
		process.stdout.write( `Wrote .wordpress-org/${ file }\n` );
	}
} finally {
	await browser.close();
}
