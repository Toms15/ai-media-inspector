/**
 * A small monoline lettering, drawn for the WordPress.org banner, so that its
 * PNGs never depend on the fonts installed where they are rendered.
 *
 * Glyphs are SVG path data on a grid where the baseline is y = 0, capitals and
 * ascenders reach y = -10 and the x-height is y = -7. Each glyph is stroked,
 * never filled, with round caps and joins. Only the characters the banner uses
 * are drawn; any other character throws, so a new label cannot silently lose a
 * letter.
 */

// Lowercase bowl: an ellipse 6.6 wide on the x-height.
const BOWL = 'M0 -3.5 A3.3 3.5 0 1 0 6.6 -3.5 A3.3 3.5 0 1 0 0 -3.5';

/** @type {Record<string, [number, string]>} Character → [width, path data]. */
const GLYPHS = {
	' ': [ 1.6, '' ],
	'·': [ 0, 'M0 -3.6 L0 -3.59' ],
	',': [ 0.8, 'M0.8 -0.8 L0 2' ],
	2: [ 6.6, 'M0.3 -7.6 A3.2 3 0 0 1 6.5 -7.2 Q6.6 -5.4 4 -3.4 L0 0 H6.8' ],
	A: [ 8, 'M0 0 L4 -10 L8 0 M1.6 -4 H6.4' ],
	C: [ 8, 'M7.6 -8.4 A4.2 5 0 1 0 7.6 -1.6' ],
	G: [ 8.4, 'M7.6 -8.4 A4.2 5 0 1 0 8.4 -4.6 H5.2' ],
	I: [ 0, 'M0 -10 V0' ],
	M: [ 9, 'M0 0 V-10 L4.5 -3.2 L9 -10 V0' ],
	N: [ 7.4, 'M0 0 V-10 L7.4 0 V-10' ],
	P: [ 6.8, 'M0 0 V-10 H3.8 A3 3 0 0 1 3.8 -4 H0' ],
	T: [ 7.6, 'M0 -10 H7.6 M3.8 -10 V0' ],
	X: [ 7.6, 'M0 -10 L7.6 0 M7.6 -10 L0 0' ],
	a: [ 6.6, `${ BOWL } M6.6 -7 V0` ],
	c: [ 6.2, 'M6 -5.7 A3.3 3.5 0 1 0 6 -1.3' ],
	d: [ 6.6, `${ BOWL } M6.6 -10.4 V0` ],
	e: [ 6.6, 'M0 -3.5 H6.6 A3.3 3.5 0 1 0 5.7 -1.1' ],
	f: [ 4.4, 'M4.4 -10.1 Q1.6 -10.9 1.6 -8.2 V0 M0 -7 H4.2' ],
	i: [ 0, 'M0 -7 V0 M0 -9.8 L0 -9.79' ],
	l: [ 0, 'M0 -10.4 V0' ],
	m: [ 10.4, 'M0 -7 V0 M0 -3.8 A2.6 3.2 0 0 1 5.2 -3.8 V0 M5.2 -3.8 A2.6 3.2 0 0 1 10.4 -3.8 V0' ],
	n: [ 6.2, 'M0 -7 V0 M0 -3.8 A3.1 3.2 0 0 1 6.2 -3.8 V0' ],
	o: [ 6.6, BOWL ],
	p: [ 6.6, `${ BOWL } M0 -7 V3.2` ],
	r: [ 4.2, 'M0 -7 V0 M0 -3.6 Q0 -7 3.6 -7 H4.2' ],
	s: [ 5.8, 'M5.6 -6 Q4.8 -7 2.9 -7 Q0.3 -7 0.3 -5.2 Q0.3 -3.7 2.9 -3.5 Q5.8 -3.3 5.8 -1.7 Q5.8 0 2.9 0 Q0.8 0 0 -1.1' ],
	t: [ 4.2, 'M1.6 -9.4 V-1.6 Q1.6 0 3.2 0 H4.2 M0 -7 H4.2' ],
	v: [ 6.4, 'M0 -7 L3.2 0 L6.4 -7' ],
	x: [ 6.2, 'M0 -7 L6.2 0 M6.2 -7 L0 0' ],
	y: [ 6.4, 'M0 -7 L3.2 0 M6.4 -7 L1.8 3.2' ],
};

// Space between two glyphs, in grid units, on top of the stroke.
const GAP = 2.4;

/**
 * Lays out one line of text as a single stroked SVG path.
 *
 * @param {string} text                    The text.
 * @param {object} options                 Placement and style.
 * @param {number} options.x               Anchor x, in user units.
 * @param {number} options.y               Baseline y, in user units.
 * @param {number} options.size            Font size: capitals are 0.7 of it.
 * @param {boolean} [options.bold]         A heavier stroke.
 * @param {'start'|'end'} [options.anchor] Which end of the line sits at x.
 * @param {string} options.fill            The colour of the stroke.
 * @return {string} An SVG <path> element.
 */
export function lettering( text, { x, y, size, bold = false, anchor = 'start', fill } ) {
	const scale = ( size * 0.7 ) / 10;
	const stroke = bold ? 1.55 : 1.15;
	const parts = [];
	let advance = 0;
	for ( const character of text ) {
		const glyph = GLYPHS[ character ];
		if ( ! glyph ) {
			throw new Error( `lettering.mjs has no glyph for "${ character }" (in "${ text }").` );
		}
		const [ width, data ] = glyph;
		if ( data ) {
			parts.push( `<path transform="translate(${ round( advance ) } 0)" d="${ data }"/>` );
		}
		advance += width + GAP;
	}
	const length = ( advance - GAP ) * scale;
	const left = anchor === 'end' ? x - length : x;
	return `<g aria-label="${ text }" transform="translate(${ round( left ) } ${ y }) scale(${ round( scale ) })" fill="none" stroke="${ fill }" stroke-width="${ stroke }" stroke-linecap="round" stroke-linejoin="round">${ parts.join( '' ) }</g>`;
}

/**
 * Rounds to three decimals, to keep the generated SVG short and stable.
 *
 * @param {number} value A number.
 * @return {number} The rounded number.
 */
function round( value ) {
	return Math.round( value * 1000 ) / 1000;
}
