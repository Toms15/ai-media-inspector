/**
 * "AI analysis" section of a single media item: "Analyse again" and the
 * manual choice, through the plugin's REST API, without reloading the page.
 * The section may appear at any time (media modal), so events are delegated
 * to the document. The server renders every piece of HTML; this module only
 * swaps it in.
 */

const SECTION = '[data-aimi-analysis]';

/**
 * Sends a request to one of the section's endpoints.
 *
 * @param {HTMLElement} section Section element.
 * @param {string}      url     Endpoint URL.
 * @param {Object}      [body]  JSON body.
 * @return {Promise<Object>} The section data.
 */
export async function send( section, url, body = {} ) {
	const response = await fetch( url, {
		method: 'POST',
		credentials: 'same-origin',
		headers: {
			Accept: 'application/json',
			'Content-Type': 'application/json',
			'X-WP-Nonce': section.dataset.aimiNonce,
		},
		body: JSON.stringify( body ),
	} );
	const data = await response.json().catch( () => null );
	if ( ! response.ok || ! data || ( 'string' !== typeof data.html && 'string' !== typeof data.message ) ) {
		throw new Error( data?.message || section.dataset.aimiFailed );
	}

	return data;
}

/**
 * Creates a new Media Library copy and exposes a same-site link to it.
 *
 * @param {HTMLElement} section Section element.
 */
export async function createIptcCopy( section ) {
	if ( 'true' === section.getAttribute( 'aria-busy' ) ) {
		return;
	}
	const message = section.querySelector( '[data-aimi-message]' );
	const buttons = section.querySelectorAll( 'button' );
	const origin = section.querySelector( '[data-aimi-origin]' ).value;
	const aiSystem = section.querySelector( '[data-aimi-ai-system]' ).value;
	const publicNotice = section.querySelector( '[data-aimi-public-notice]' ).checked;
	section.setAttribute( 'aria-busy', 'true' );
	buttons.forEach( ( button ) => button.setAttribute( 'aria-disabled', 'true' ) );
	message.textContent = section.dataset.aimiBusy;
	try {
		const data = await send( section, section.dataset.aimiIptcUrl, { origin, ai_system: aiSystem, public_notice: publicNotice } );
		message.textContent = data.message;
		if ( 'string' === typeof data.url ) {
			const url = new URL( data.url, window.location.href );
			if ( url.origin === window.location.origin ) {
				const link = document.createElement( 'a' );
				link.href = url.href;
				link.textContent = ` ${ data.open_label || 'Open the new copy' }`;
				message.append( link );
			}
		}
	} catch ( error ) {
		message.textContent = error.message || section.dataset.aimiFailed;
	} finally {
		section.removeAttribute( 'aria-busy' );
		buttons.forEach( ( button ) => button.removeAttribute( 'aria-disabled' ) );
		syncSave( section );
	}
}

/**
 * Makes "Save choice" available only while the select differs from the
 * stored Manual choice. `aria-disabled`, not `disabled`, so focus stays on it.
 *
 * @param {HTMLElement} section Section element.
 */
export function syncSave( section ) {
	const select = section.querySelector( '[data-aimi-choice]' );
	const save = section.querySelector( '[data-aimi-save]' );
	if ( select.value === select.dataset.aimiSaved ) {
		save.setAttribute( 'aria-disabled', 'true' );
	} else {
		save.removeAttribute( 'aria-disabled' );
	}
}

/** Enables the tool and public-label controls only for AI-generated or AI-edited copies. */
export function syncPublicNotice( section ) {
	const origin = section.querySelector( '[data-aimi-origin]' );
	const notice = section.querySelector( '[data-aimi-public-notice]' );
	const aiSystem = section.querySelector( '[data-aimi-ai-system]' );
	const canDeclareAi = [ 'generated', 'edited' ].includes( origin.value );
	notice.disabled = ! canDeclareAi;
	aiSystem.disabled = ! canDeclareAi;
	if ( notice.disabled ) {
		notice.checked = false;
		aiSystem.value = '';
	}
}

/**
 * Shows new data in the section, keeping the technical details open if they
 * were. A choice made but not saved survives the update: only "Save choice"
 * records a Manual choice.
 *
 * @param {HTMLElement} section Section element.
 * @param {Object}      data    Section data from the REST API.
 * @return {boolean} Whether an unsaved choice is still pending.
 */
export function update( section, data ) {
	const summary = section.querySelector( '[data-aimi-summary]' );
	const open = summary.querySelector( '[data-aimi-technical]' )?.open ?? false;
	summary.innerHTML = data.html;
	const technical = summary.querySelector( '[data-aimi-technical]' );
	if ( technical ) {
		technical.open = open;
	}

	const select = section.querySelector( '[data-aimi-choice]' );
	const pending = select.value !== select.dataset.aimiSaved ? select.value : null;
	select.dataset.aimiSaved = data.manual_choice.choice;
	select.value = pending ?? data.manual_choice.choice;

	return select.value !== select.dataset.aimiSaved;
}

/**
 * Passes the new Effective status to the media library's attachment model,
 * so a grid thumbnail's status badge follows a saved Manual choice or a new
 * Analysis without a reload. Mirrors the fields the server adds to the
 * model: empty unless the status is "Generated with AI" or "Edited with AI".
 *
 * @param {Object} data  Section data from the REST API.
 * @param {Object} [wp]  `window.wp`.
 */
export function syncModel( data, wp = window.wp ) {
	const model = wp?.media?.attachment?.( data.id );
	if ( ! model ) {
		return;
	}

	const ai = [ 'generated', 'edited' ].includes( data.status );
	model.set( {
		aimiStatus: ai ? data.status : '',
		aimiStatusLabel: ai ? data.status_label : '',
	} );
}

/**
 * Runs one action, announcing progress and the result in the live region.
 * Buttons stay focusable while busy (`aria-disabled`), so focus never jumps.
 *
 * @param {HTMLElement} section Section element.
 * @param {string}      url     Endpoint URL.
 * @param {Object}      [body]  JSON body.
 */
export async function run( section, url, body ) {
	if ( 'true' === section.getAttribute( 'aria-busy' ) ) {
		return;
	}

	const message = section.querySelector( '[data-aimi-message]' );
	const buttons = section.querySelectorAll( 'button' );
	section.setAttribute( 'aria-busy', 'true' );
	buttons.forEach( ( button ) => button.setAttribute( 'aria-disabled', 'true' ) );
	message.textContent = section.dataset.aimiBusy;

	try {
		const data = await send( section, url, body );
		const pending = update( section, data );
		syncModel( data );
		const unsaved = section.querySelector( '[data-aimi-choice]' ).dataset.aimiUnsaved;
		message.textContent = pending ? `${ data.message } ${ unsaved }`.trim() : data.message;
	} catch ( error ) {
		message.textContent = error.message || section.dataset.aimiFailed;
	} finally {
		section.removeAttribute( 'aria-busy' );
		buttons.forEach( ( button ) => button.removeAttribute( 'aria-disabled' ) );
		syncSave( section );
	}
}

/**
 * Wires the delegated listeners once.
 *
 * @param {Document} doc Document to listen on.
 */
export function init( doc = document ) {
	doc.addEventListener( 'click', ( event ) => {
		const button = event.target.closest?.( '[data-aimi-rescan], [data-aimi-save], [data-aimi-iptc-copy]' );
		const section = button?.closest( SECTION );
		if ( ! section ) {
			return;
		}

		event.preventDefault();
		if ( 'true' === button.getAttribute( 'aria-disabled' ) ) {
			return;
		}
		if ( button.hasAttribute( 'data-aimi-iptc-copy' ) ) {
			createIptcCopy( section );
		} else if ( button.hasAttribute( 'data-aimi-rescan' ) ) {
			run( section, section.dataset.aimiRescanUrl );
		} else {
			const choice = section.querySelector( '[data-aimi-choice]' ).value;
			run( section, section.dataset.aimiChoiceUrl, { choice } );
		}
	} );

	// The media modal saves its compat fields on any change and re-renders
	// them; the choice is saved only with its button, so stop it here. A
	// changed choice is announced as unsaved: the edit screen's "Update"
	// does not save it, and "Save choice" is available only then.
	doc.addEventListener(
		'change',
		( event ) => {
			const section = event.target.closest?.( SECTION );
			if ( ! section ) {
				return;
			}

			event.stopPropagation();
			const select = event.target.closest( '[data-aimi-choice]' );
			if ( event.target.closest( '[data-aimi-origin]' ) ) {
				syncPublicNotice( section );
			}
			if ( select ) {
				section.querySelector( '[data-aimi-message]' ).textContent =
					select.value === select.dataset.aimiSaved ? '' : select.dataset.aimiUnsaved;
				syncSave( section );
			}
		},
		true
	);
}

init();
