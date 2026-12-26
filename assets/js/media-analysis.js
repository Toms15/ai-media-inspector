/**
 * "AI analysis" section of a single media item: "Analyse again" and the
 * manual choice, through the plugin's REST API, without reloading the page.
 * The section may appear at any time (media modal), so events are delegated
 * to the document. The server renders every piece of HTML; this module only
 * swaps it in.
 */

const SECTION = '[data-imprinta-analysis]';

/**
 * Sends a request to one of the section's endpoints.
 *
 * @param {HTMLElement} section Section element.
 * @param {string}      url     Endpoint URL.
 * @param {Object}      [body]  JSON body.
 * @return {Promise<Object>} The section data, or what a Marked copy returns.
 * @throws {Error} With the server's message and its `data`, on failure.
 */
export async function send( section, url, body = {} ) {
	const response = await fetch( url, {
		method: 'POST',
		credentials: 'same-origin',
		headers: {
			Accept: 'application/json',
			'Content-Type': 'application/json',
			'X-WP-Nonce': section.dataset.imprintaNonce,
		},
		body: JSON.stringify( body ),
	} ).catch( () => {
		// Never reached the server: the browser's own text is not translated.
		throw new Error( section.dataset.imprintaFailed );
	} );
	const data = await response.json().catch( () => null );
	if ( ! response.ok || ! data || 'string' !== typeof data.message ) {
		const error = new Error( data?.message || section.dataset.imprintaFailed );
		error.data = data?.data ?? null;
		throw error;
	}

	return data;
}

/**
 * Makes "Save choice" available only while the select differs from the
 * stored Manual choice. `aria-disabled`, not `disabled`, so focus stays on it.
 *
 * @param {HTMLElement} section Section element.
 */
export function syncSave( section ) {
	const select = section.querySelector( '[data-imprinta-choice]' );
	const save = section.querySelector( '[data-imprinta-save]' );
	if ( select.value === select.dataset.imprintaSaved ) {
		save.setAttribute( 'aria-disabled', 'true' );
	} else {
		save.removeAttribute( 'aria-disabled' );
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
	const summary = section.querySelector( '[data-imprinta-summary]' );
	const open = summary.querySelector( '[data-imprinta-technical]' )?.open ?? false;
	summary.innerHTML = data.html;
	const technical = summary.querySelector( '[data-imprinta-technical]' );
	if ( technical ) {
		technical.open = open;
	}

	const select = section.querySelector( '[data-imprinta-choice]' );
	const pending = select.value !== select.dataset.imprintaSaved ? select.value : null;
	select.dataset.imprintaSaved = data.manual_choice.choice;
	select.value = pending ?? data.manual_choice.choice;

	return select.value !== select.dataset.imprintaSaved;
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
		imprintaStatus: ai ? data.status : '',
		imprintaStatusLabel: ai ? data.status_label : '',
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

	const message = section.querySelector( '[data-imprinta-message]' );
	const buttons = section.querySelectorAll( 'button' );
	section.setAttribute( 'aria-busy', 'true' );
	buttons.forEach( ( button ) => button.setAttribute( 'aria-disabled', 'true' ) );
	message.textContent = section.dataset.imprintaBusy;

	try {
		const data = await send( section, url, body );
		const pending = update( section, data );
		syncModel( data );
		if ( false === data.writable ) {
			section.querySelector( '[data-imprinta-write]' )?.remove();
		}
		const unsaved = section.querySelector( '[data-imprinta-choice]' ).dataset.imprintaUnsaved;
		message.textContent = pending ? `${ data.message } ${ unsaved }`.trim() : data.message;
	} catch ( error ) {
		message.textContent = error.message || section.dataset.imprintaFailed;
	} finally {
		section.removeAttribute( 'aria-busy' );
		buttons.forEach( ( button ) => button.removeAttribute( 'aria-disabled' ) );
		syncSave( section );
	}
}

/**
 * Marker writing: a Marked copy (a link to it follows the message) or, when
 * the site writes to the image's own files, after a confirmation, the
 * section updated in place. A different AI system name in the file comes
 * back with the refusal and fills the field. Links only to this site.
 *
 * @param {HTMLElement} section Section element.
 * @param {Function}    [confirm] Asks the person to confirm.
 */
export async function write( section, confirm = window.confirm.bind( window ) ) {
	const form = section.querySelector( '[data-imprinta-write]' );
	if ( ! form || 'true' === section.getAttribute( 'aria-busy' ) ) {
		return;
	}

	const message = section.querySelector( '[data-imprinta-message]' );
	const origin = form.querySelector( '[data-imprinta-origin]' );
	const name = form.querySelector( '[data-imprinta-ai-system]' );
	if ( ! origin.value ) {
		message.textContent = form.dataset.imprintaMissing;
		origin.focus();
		return;
	}
	if ( form.dataset.imprintaConfirm && ! confirm( form.dataset.imprintaConfirm ) ) {
		return;
	}

	const buttons = section.querySelectorAll( 'button' );
	section.setAttribute( 'aria-busy', 'true' );
	buttons.forEach( ( button ) => button.setAttribute( 'aria-disabled', 'true' ) );
	message.textContent = section.dataset.imprintaBusy;

	try {
		const data = await send( section, form.dataset.imprintaWriteUrl, {
			origin: origin.value,
			ai_system: name.value,
			names_system: form.querySelector( '[data-imprinta-names-system]' ).checked,
		} );
		if ( 'string' === typeof data.html ) {
			update( section, data );
			syncModel( data );
			if ( false === data.writable ) {
				form.remove();
			}
		}
		message.textContent = data.message;
		const url = 'string' === typeof data.url ? new URL( data.url, window.location.href ) : null;
		if ( url && url.origin === window.location.origin ) {
			const link = document.createElement( 'a' );
			link.href = url.href;
			link.textContent = data.link;
			message.append( ' ', link );
		}
	} catch ( error ) {
		message.textContent = error.message || section.dataset.imprintaFailed;
		if ( 'string' === typeof error.data?.existing_ai_system ) {
			name.value = error.data.existing_ai_system;
		}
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
		const button = event.target.closest?.( '[data-imprinta-rescan], [data-imprinta-save], [data-imprinta-write-button]' );
		const section = button?.closest( SECTION );
		if ( ! section ) {
			return;
		}

		event.preventDefault();
		if ( 'true' === button.getAttribute( 'aria-disabled' ) ) {
			return;
		}
		if ( button.hasAttribute( 'data-imprinta-write-button' ) ) {
			write( section );
		} else if ( button.hasAttribute( 'data-imprinta-rescan' ) ) {
			run( section, section.dataset.imprintaRescanUrl );
		} else {
			const choice = section.querySelector( '[data-imprinta-choice]' ).value;
			run( section, section.dataset.imprintaChoiceUrl, { choice } );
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
			const select = event.target.closest( '[data-imprinta-choice]' );
			if ( select ) {
				section.querySelector( '[data-imprinta-message]' ).textContent =
					select.value === select.dataset.imprintaSaved ? '' : select.dataset.imprintaUnsaved;
				syncSave( section );
			}
		},
		true
	);
}

init();
