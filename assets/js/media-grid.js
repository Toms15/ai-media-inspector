/**
 * Adds a non-interactive status icon to generated and edited media thumbnails.
 */

/**
 * Adds or removes the status marker on a rendered media attachment view.
 *
 * @param {Object} view Media attachment view.
 */
function decorate( view ) {
	const model = view.model;
	const status = model.get( 'aimiStatus' );
	const label = model.get( 'aimiStatusLabel' );
	const iconUrl = model.get( 'aimiStatusIconUrl' );
	const preview = view.el.querySelector( '.attachment-preview' );
	const existing = view.el.querySelector( '[data-aimi-grid-status]' );

	view.el.classList.remove( 'aimi-grid-generated', 'aimi-grid-edited' );
	existing?.remove();

	if ( ! preview || ! label || ! iconUrl || ! [ 'generated', 'edited' ].includes( status ) ) {
		return;
	}

	const marker = document.createElement( 'span' );
	marker.className = `aimi-status-icon aimi-status-icon--grid aimi-status-icon--${ status }`;
	marker.setAttribute( 'data-aimi-grid-status', status );
	marker.setAttribute( 'role', 'img' );
	marker.setAttribute( 'aria-label', label );
	marker.setAttribute( 'title', label );

	const icon = document.createElement( 'img' );
	icon.src = iconUrl;
	icon.alt = '';
	icon.setAttribute( 'aria-hidden', 'true' );
	marker.append( icon );

	view.el.classList.add( `aimi-grid-${ status }` );
	preview.append( marker );
}

/**
 * Wraps core's attachment renderer once the Media Library views are available.
 */
function install() {
	const Attachment = window.wp?.media?.view?.Attachment;
	if ( ! Attachment || Attachment.prototype.aimiGridDecorated ) {
		return;
	}

	const render = Attachment.prototype.render;
	Attachment.prototype.render = function () {
		const result = render.apply( this, arguments );
		decorate( this );
		return result;
	};
	Attachment.prototype.aimiGridDecorated = true;
}

install();
document.addEventListener( 'DOMContentLoaded', install, { once: true } );
