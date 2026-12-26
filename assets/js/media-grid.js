/**
 * The Media Library grid: status badges and filters.
 *
 * Marks grid thumbnails whose Effective status is "Generated
 * with AI" or "Edited with AI". Each status has its own glyph, so it never
 * depends on colour, and its label describes the thumbnail's checkbox for
 * screen readers. The badge is not interactive.
 *
 * Adds the status and provenance filters of the list view to the grid's
 * toolbar. PHP sends them, with translated labels, on the Media Library page
 * only (`MediaList::add_grid_filters()`), and answers the filtered request.
 */

const SVG_NS = 'http://www.w3.org/2000/svg';

/**
 * One glyph per status: Phosphor Icons "Star Four" and "Magic Wand", fill
 * weight (MIT, see licenses/Phosphor.txt).
 */
export const GLYPHS = {
	generated:
		'M240,128a15.79,15.79,0,0,1-10.5,15l-63.44,23.07L143,229.5a16,16,0,0,1-30,0L89.94,166.06,26.5,143a16,16,0,0,1,0-30L89.94,89.94,113,26.5a16,16,0,0,1,30,0l23.07,63.44L229.5,113A15.79,15.79,0,0,1,240,128Z',
	edited:
		'M248,152a8,8,0,0,1-8,8H224v16a8,8,0,0,1-16,0V160H192a8,8,0,0,1,0-16h16V128a8,8,0,0,1,16,0v16h16A8,8,0,0,1,248,152ZM56,72H72V88a8,8,0,0,0,16,0V72h16a8,8,0,0,0,0-16H88V40a8,8,0,0,0-16,0V56H56a8,8,0,0,0,0,16ZM184,192h-8v-8a8,8,0,0,0-16,0v8h-8a8,8,0,0,0,0,16h8v8a8,8,0,0,0,16,0v-8h8a8,8,0,0,0,0-16ZM219.31,80,80,219.31a16,16,0,0,1-22.62,0L36.68,198.63a16,16,0,0,1,0-22.63L176,36.69a16,16,0,0,1,22.63,0l20.68,20.68A16,16,0,0,1,219.31,80ZM208,68.69,187.31,48l-32,32L176,100.69Z',
};

/**
 * Builds the badge: the glyph, hidden from assistive technology, and the
 * label as visually hidden text the thumbnail points to.
 *
 * @param {Document} doc    Document.
 * @param {string}   status `generated` or `edited`.
 * @param {string}   label  Translated status label.
 * @param {string}   id     Id of the label element.
 * @return {HTMLElement} Badge.
 */
export function badge( doc, status, label, id ) {
	const marker = doc.createElement( 'span' );
	marker.className = `imprinta-status-icon imprinta-status-icon--${ status }`;
	marker.dataset.imprintaGridStatus = status;

	const svg = doc.createElementNS( SVG_NS, 'svg' );
	svg.setAttribute( 'viewBox', '0 0 256 256' );
	svg.setAttribute( 'fill', 'currentColor' );
	svg.setAttribute( 'aria-hidden', 'true' );
	svg.setAttribute( 'focusable', 'false' );
	const path = doc.createElementNS( SVG_NS, 'path' );
	path.setAttribute( 'd', GLYPHS[ status ] );
	svg.append( path );

	const text = doc.createElement( 'span' );
	text.id = id;
	text.className = 'screen-reader-text';
	text.textContent = label;

	marker.append( svg, text );
	return marker;
}

/**
 * Adds, replaces or removes the badge of one attachment view, and keeps the
 * thumbnail's `aria-describedby` pointing at its label. Core's checkbox role
 * makes the thumbnail's children presentational, so the label must reach it
 * by reference.
 *
 * @param {Object} view Attachment view.
 */
export function decorate( view ) {
	const el = view.el;
	const id = `imprinta-grid-status-${ view.cid }`;
	const status = view.model.get( 'imprintaStatus' );
	const label = view.model.get( 'imprintaStatusLabel' );
	const preview = el.querySelector( '.attachment-preview' );

	el.querySelector( '[data-imprinta-grid-status]' )?.remove();
	const described = ( el.getAttribute( 'aria-describedby' ) || '' ).split( /\s+/ ).filter( ( token ) => token && token !== id );

	if ( preview && label && Object.hasOwn( GLYPHS, status ) ) {
		preview.append( badge( el.ownerDocument, status, label, id ) );
		described.push( id );
	}

	if ( described.length ) {
		el.setAttribute( 'aria-describedby', described.join( ' ' ) );
	} else {
		el.removeAttribute( 'aria-describedby' );
	}
}

/**
 * Wraps the renderer of the library thumbnails only: the small thumbnails
 * of the selection bar stay as they are. Core renders a library thumbnail
 * again whenever its model changes, so a saved Manual choice updates the
 * badge without a reload.
 *
 * @param {Object} [media] `wp.media`.
 */
export function install( media = window.wp?.media ) {
	const Library = media?.view?.Attachment?.Library;
	if ( ! Library || Object.hasOwn( Library.prototype, 'imprintaDecorated' ) ) {
		return;
	}

	const render = Library.prototype.render;
	Library.prototype.render = function ( ...args ) {
		const result = render.apply( this, args );
		decorate( this );
		return result;
	};
	Library.prototype.imprintaDecorated = true;
}

/**
 * A toolbar select that sets one property of the library query. "All" sets
 * it to null, which core leaves out of the request. Core's base view writes
 * option texts as HTML, so the labels are escaped here.
 *
 * @param {Object} media   `wp.media`.
 * @param {Object} control Filter sent by PHP: name, id, label, all, options.
 * @return {Function} View class.
 */
function filterView( media, control ) {
	const { escape } = window._;
	return media.view.AttachmentFilters.extend( {
		id: control.id,
		createFilters() {
			this.filters = { all: { text: escape( control.all ), props: { [ control.name ]: null }, priority: 1 } };
			control.options.forEach( ( { value, label }, index ) => {
				this.filters[ value ] = { text: escape( label ), props: { [ control.name ]: value }, priority: index + 2 };
			} );
		},
	} );
}

/**
 * Adds the filters to the toolbar of the Media Library grid, after core's
 * type and date filters and before "Bulk select".
 *
 * @param {Object} [media] `wp.media`.
 */
export function installFilters( media = window.wp?.media ) {
	const Browser = media?.view?.AttachmentsBrowser;
	const controls = media?.view?.settings?.imprintaFilters;
	if ( ! Browser || ! Array.isArray( controls ) || Object.hasOwn( Browser.prototype, 'imprintaFiltered' ) ) {
		return;
	}

	const createToolbar = Browser.prototype.createToolbar;
	Browser.prototype.createToolbar = function ( ...args ) {
		createToolbar.apply( this, args );
		if ( ! this.controller.isModeActive( 'grid' ) ) {
			return;
		}

		controls.forEach( ( control, index ) => {
			const priority = -74 + index;
			const label = new media.view.Label( { value: control.label, attributes: { for: control.id }, priority } );
			const Filter = filterView( media, control );
			const select = new Filter( { controller: this.controller, model: this.collection.props, priority } );
			this.toolbar.set( `${ control.id }-label`, label.render() );
			this.toolbar.set( control.id, select.render() );
		} );
	};
	Browser.prototype.imprintaFiltered = true;
}

/**
 * Installs both parts, each once.
 */
function installAll() {
	install();
	installFilters();
}

installAll();
document.addEventListener( 'DOMContentLoaded', installAll, { once: true } );
