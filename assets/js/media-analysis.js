/**
 * "AI analysis" section of a single media item: "Analyse again" and the
 * manual choice, through the plugin's REST API, without reloading the page.
 * The section may appear at any time (media modal), so events are delegated
 * to the document. The server renders every piece of HTML; this module only
 * swaps it in. Fields other plugins add (`imprinta_analysis_section`) are sent
 * with the manual choice, as its context.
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
 * The values of the fields added by other plugins, by their key: booleans for
 * checkboxes, numbers for number fields, texts for the rest. Left out: disabled
 * fields, unchecked radios, empty numbers and files. The options chosen in a
 * multiple select are joined with commas, because the server takes no lists.
 *
 * @param {ParentNode} root Where to look.
 * @return {Object<string, string|number|boolean>} Context of the Manual choice.
 */
export function addedValues( root ) {
	const values = [];
	root.querySelectorAll( '[data-imprinta-context]' ).forEach( ( field ) => {
		const key = field.dataset.imprintaContext;
		if ( field.matches( ':disabled' ) || undefined === field.value || 'file' === field.type ) {
			return;
		}

		if ( 'checkbox' === field.type ) {
			values.push( [ key, field.checked ] );
		} else if ( 'radio' === field.type ) {
			if ( field.checked ) {
				values.push( [ key, field.value ] );
			}
		} else if ( 'number' === field.type || 'range' === field.type ) {
			if ( Number.isFinite( field.valueAsNumber ) ) {
				values.push( [ key, field.valueAsNumber ] );
			}
		} else if ( 'select-multiple' === field.type ) {
			values.push( [ key, Array.from( field.selectedOptions, ( option ) => option.value ).join( ',' ) ] );
		} else {
			values.push( [ key, String( field.value ) ] );
		}
	} );

	return Object.fromEntries( values );
}

/**
 * The value each added hidden field had before a script first changed it:
 * setting the value of a hidden field also replaces its default.
 *
 * @type {WeakMap<HTMLInputElement, string>}
 */
const hiddenInitial = new WeakMap();

/**
 * A copy of the added fields, each back to its initial value. Not the HTML
 * parsed again: that would drop a blank line at the start of a textarea.
 *
 * @param {HTMLElement} added What other plugins added.
 * @return {HTMLElement} The copy, outside the page.
 */
function initialCopy( added ) {
	const fields = 'input, textarea, option';
	const originals = added.querySelectorAll( fields );
	const copy = added.cloneNode( true );
	copy.querySelectorAll( fields ).forEach( ( field, index ) => {
		if ( field.matches( 'option' ) ) {
			field.selected = field.defaultSelected;
		} else if ( [ 'checkbox', 'radio' ].includes( field.type ) ) {
			field.checked = field.defaultChecked;
		} else if ( 'hidden' === field.type ) {
			field.value = hiddenInitial.get( originals[ index ] ) ?? field.value;
		} else if ( 'file' !== field.type ) {
			field.value = field.defaultValue;
		}
	} );

	return copy;
}

/**
 * Whether an added field differs from what was last saved or, before any
 * save, from what the server rendered: a copy with every field back to its
 * initial value.
 *
 * @param {HTMLElement} section Section element.
 * @return {boolean} Whether there is something to send.
 */
function addedChanged( section ) {
	const added = section.querySelector( '[data-imprinta-added]' );
	if ( ! added ) {
		return false;
	}

	const saved = added.dataset.imprintaSaved ?? JSON.stringify( addedValues( initialCopy( added ) ) );

	return JSON.stringify( addedValues( added ) ) !== saved;
}

/**
 * Shows what other plugins print now, unless a field holds something not
 * saved yet. Focus stays on the same field, or goes to "Save choice" when
 * that field is gone.
 *
 * @param {HTMLElement} section Section element.
 * @param {string|null} html    New HTML; null when the server had none to give.
 * @param {Object}      [sent]  Values just saved with the Manual choice.
 */
function updateAdded( section, html, sent ) {
	const added = section.querySelector( '[data-imprinta-added]' );
	if ( ! added ) {
		return;
	}

	if ( sent ) {
		added.dataset.imprintaSaved = JSON.stringify( sent );
	}
	if ( 'string' !== typeof html || addedChanged( section ) ) {
		return;
	}

	const focused = added.contains( document.activeElement ) ? document.activeElement : null;
	added.innerHTML = html;
	delete added.dataset.imprintaSaved;
	if ( focused ) {
		const key = focused.dataset.imprintaContext;
		const same = Array.from( added.querySelectorAll( '[data-imprinta-context]' ) ).find(
			( field ) => field.dataset.imprintaContext === key && ! field.matches( ':disabled' )
		);
		( same ?? section.querySelector( '[data-imprinta-save]' ) ).focus();
	}
}

/**
 * Whether the select or an added field holds something not saved yet.
 *
 * @param {HTMLElement} section Section element.
 * @return {boolean} Whether "Save choice" has something to save.
 */
function isPending( section ) {
	const select = section.querySelector( '[data-imprinta-choice]' );

	return select.value !== select.dataset.imprintaSaved || addedChanged( section );
}

/**
 * Makes "Save choice" available only while the select differs from the
 * stored Manual choice, or an added field was changed. `aria-disabled`, not
 * `disabled`, so focus stays on it.
 *
 * @param {HTMLElement} section Section element.
 * @return {boolean} Whether it is available.
 */
export function syncSave( section ) {
	const save = section.querySelector( '[data-imprinta-save]' );
	const pending = isPending( section );
	if ( pending ) {
		save.removeAttribute( 'aria-disabled' );
	} else {
		save.setAttribute( 'aria-disabled', 'true' );
	}

	return pending;
}

/**
 * Shows new data in the section, keeping the technical details open if they
 * were. A choice made, or an added field filled in, but not saved survives
 * the update: only "Save choice" records a Manual choice.
 *
 * @param {HTMLElement} section Section element.
 * @param {Object}      data    Section data from the REST API.
 * @param {Object}      [sent]  Values of the added fields just saved.
 * @return {boolean} Whether something unsaved is still pending.
 */
export function update( section, data, sent ) {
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
	updateAdded( section, data.added_html, sent );

	return isPending( section );
}

/**
 * Passes the new Effective status to the media library's attachment model,
 * so a grid thumbnail's status badge follows a saved Manual choice or a new
 * Analysis without a reload. Mirrors the fields the server adds to the
 * model: empty unless the status is "Generated with AI" or "Edited with AI".
 * The media modal draws the section from the model each time it shows the
 * image, so its HTML there is brought up to date too.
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

	const compat = model.get( 'compat' );
	if ( compat?.item ) {
		// Silent: the section on screen is already up to date.
		model.set( { compat: { ...compat, item: storedItem( compat.item, data ) } }, { silent: true } );
	}
}

/**
 * The modal's HTML for an image's extra fields, with the section as stored
 * now: nothing of what is only typed on screen.
 *
 * @param {string} item HTML of the fields, every plugin's.
 * @param {Object} data Section data from the REST API.
 * @return {string} The same HTML, with the section up to date.
 */
function storedItem( item, data ) {
	const { body } = new DOMParser().parseFromString( item, 'text/html' );
	const section = body.querySelector( SECTION );
	if ( ! section ) {
		return item;
	}

	section.querySelector( '[data-imprinta-summary]' ).innerHTML = data.html;
	const select = section.querySelector( '[data-imprinta-choice]' );
	select.dataset.imprintaSaved = data.manual_choice.choice;
	Array.from( select.options ).forEach( ( option ) => option.toggleAttribute( 'selected', option.value === data.manual_choice.choice ) );
	const added = section.querySelector( '[data-imprinta-added]' );
	if ( added && 'string' === typeof data.added_html ) {
		added.innerHTML = data.added_html;
	}
	if ( false === data.writable ) {
		section.querySelector( '[data-imprinta-write]' )?.remove();
	}
	// As the server preselects it: the origin the choice names, or the empty option.
	const origins = Array.from( section.querySelector( '[data-imprinta-origin]' )?.options ?? [] );
	const origin = origins.find( ( option ) => option.value === data.manual_choice.choice )?.value ?? '';
	origins.forEach( ( option ) => option.toggleAttribute( 'selected', option.value === origin ) );

	// Parsing drops the first line break of these elements: write it twice.
	body.querySelectorAll( 'textarea, pre' ).forEach( ( element ) => {
		if ( element.textContent.startsWith( '\n' ) ) {
			element.prepend( '\n' );
		}
	} );

	return body.innerHTML;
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
		const pending = update( section, data, body?.context );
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
 * After a change in an added field: says it is unsaved once, not at every
 * key, and never over the refusal the person is answering. While a request
 * runs, its end brings "Save choice" up to date.
 *
 * @param {HTMLElement} section Section element.
 */
function addedFieldChanged( section ) {
	if ( 'true' === section.getAttribute( 'aria-busy' ) ) {
		return;
	}

	const before = 'true' !== section.querySelector( '[data-imprinta-save]' ).getAttribute( 'aria-disabled' );
	const pending = syncSave( section );
	if ( pending !== before ) {
		section.querySelector( '[data-imprinta-message]' ).textContent = pending
			? section.querySelector( '[data-imprinta-choice]' ).dataset.imprintaUnsaved
			: '';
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
			const body = { choice: section.querySelector( '[data-imprinta-choice]' ).value };
			const added = section.querySelector( '[data-imprinta-added]' );
			if ( added ) {
				body.context = addedValues( added );
			}
			run( section, section.dataset.imprintaChoiceUrl, body );
		}
	} );

	// The media modal saves its compat fields on any change and re-renders
	// them; the choice is saved only with its button, so stop it here (added
	// fields too: their own scripts can listen to `input`). A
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
				section.querySelector( '[data-imprinta-message]' ).textContent = syncSave( section ) ? select.dataset.imprintaUnsaved : '';
			}
		},
		true
	);

	doc.addEventListener( 'input', ( event ) => {
		const section = event.target.closest?.( '[data-imprinta-added]' )?.closest( SECTION );
		if ( section ) {
			addedFieldChanged( section );
		}
	} );

	// Only a script changes a hidden field, and no event says so: its `value`
	// attribute does.
	new MutationObserver( ( records ) => {
		const sections = new Set();
		records.forEach( ( { target, oldValue } ) => {
			const section = target.matches( '[data-imprinta-added] input[type="hidden"][data-imprinta-context]' ) && target.closest( SECTION );
			if ( section ) {
				if ( ! hiddenInitial.has( target ) ) {
					hiddenInitial.set( target, oldValue ?? '' );
				}
				sections.add( section );
			}
		} );
		sections.forEach( addedFieldChanged );
	} ).observe( doc, { subtree: true, attributeFilter: [ 'value' ], attributeOldValue: true } );

	// Enter in an added field would submit the edit screen's form, which does
	// not save the field: it presses "Save choice" instead, unless the field
	// has used the key itself.
	doc.addEventListener( 'keydown', ( event ) => {
		const section = event.target.closest?.( '[data-imprinta-added] input[data-imprinta-context]' )?.closest( SECTION );
		if ( section && 'Enter' === event.key && ! event.isComposing && ! event.defaultPrevented ) {
			event.preventDefault();
			section.querySelector( '[data-imprinta-save]' ).click();
		}
	} );
}

init();
