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
	if ( ! response.ok || ! data || 'string' !== typeof data.html ) {
		throw new Error( data?.message || section.dataset.aimiFailed );
	}

	return data;
}

/**
 * Shows new data in the section, keeping the technical details open if they were.
 *
 * @param {HTMLElement} section Section element.
 * @param {Object}      data    Section data from the REST API.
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
	select.value = data.manual_choice.choice;
	select.dataset.aimiSaved = data.manual_choice.choice;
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
		update( section, data );
		message.textContent = data.message;
	} catch ( error ) {
		message.textContent = error.message || section.dataset.aimiFailed;
	} finally {
		section.removeAttribute( 'aria-busy' );
		buttons.forEach( ( button ) => button.removeAttribute( 'aria-disabled' ) );
	}
}

/**
 * Wires the delegated listeners once.
 *
 * @param {Document} doc Document to listen on.
 */
export function init( doc = document ) {
	doc.addEventListener( 'click', ( event ) => {
		const button = event.target.closest?.( '[data-aimi-rescan], [data-aimi-save]' );
		const section = button?.closest( SECTION );
		if ( ! section ) {
			return;
		}

		event.preventDefault();
		if ( button.hasAttribute( 'data-aimi-rescan' ) ) {
			run( section, section.dataset.aimiRescanUrl );
		} else {
			const choice = section.querySelector( '[data-aimi-choice]' ).value;
			run( section, section.dataset.aimiChoiceUrl, { choice } );
		}
	} );

	// The media modal saves its compat fields on any change and re-renders
	// them; the choice is saved only with its button, so stop it here. A
	// changed choice is announced as unsaved: the edit screen's "Update"
	// does not save it.
	doc.addEventListener(
		'change',
		( event ) => {
			const section = event.target.closest?.( SECTION );
			if ( ! section ) {
				return;
			}

			event.stopPropagation();
			const select = event.target.closest( '[data-aimi-choice]' );
			if ( select ) {
				section.querySelector( '[data-aimi-message]' ).textContent =
					select.value === select.dataset.aimiSaved ? '' : select.dataset.aimiUnsaved;
			}
		},
		true
	);
}

init();
