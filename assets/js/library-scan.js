/**
 * Media > AI analysis: drives the Library scan through the plugin's REST
 * API, one batch at a time, while the page is open. The server renders
 * every piece of HTML and every message; this module swaps them in, shows
 * the buttons that fit the state and keeps focus on a visible control.
 * The holder token lives in sessionStorage, so a reloaded tab carries on
 * with its own scan; a closed page leaves the scan to be resumed.
 */

const ROOT = '[data-imprinta-scan]';
const TOKEN_KEY = 'imprinta-scan-token';

/**
 * Sends a POST request to one of the scan endpoints.
 *
 * @param {HTMLElement} root Page root.
 * @param {string}      url  Endpoint URL.
 * @param {Object}      body JSON body.
 * @return {Promise<Object>} The scan data.
 */
export async function post( root, url, body = {} ) {
	const response = await fetch( url, {
		method: 'POST',
		credentials: 'same-origin',
		headers: {
			Accept: 'application/json',
			'Content-Type': 'application/json',
			'X-WP-Nonce': root.dataset.imprintaNonce,
		},
		body: JSON.stringify( body ),
	} ).catch( () => {
		// Never reached the server: the browser's own text is not translated.
		throw new Error( '' );
	} );
	const data = await response.json().catch( () => null );
	if ( ! response.ok || ! data || 'string' !== typeof data.html ) {
		const error = new Error( data?.message || '' );
		// A refused request (409) still describes the scan as it stands.
		error.scan = 'string' === typeof data?.data?.html ? data.data : null;
		throw error;
	}

	return data;
}

/**
 * Whether an element is shown: neither it nor an ancestor is `hidden`.
 *
 * @param {HTMLElement} element Element.
 * @return {boolean} Whether it is shown.
 */
function shown( element ) {
	return ! element.closest( '[hidden]' );
}

/**
 * Wires one scan page.
 *
 * @param {HTMLElement} root Page root.
 * @return {Object} The page's actions, for the event handlers.
 */
export function scanPage( root ) {
	const strings = JSON.parse( root.dataset.imprintaStrings );
	const urls = JSON.parse( root.dataset.imprintaUrls );
	const el = {
		summary: root.querySelector( '[data-imprinta-summary]' ),
		form: root.querySelector( '[data-imprinta-start-form]' ),
		start: root.querySelector( '[data-imprinta-start]' ),
		job: root.querySelector( '[data-imprinta-job]' ),
		pause: root.querySelector( '[data-imprinta-pause]' ),
		resume: root.querySelector( '[data-imprinta-resume]' ),
		cancel: root.querySelector( '[data-imprinta-cancel]' ),
		message: root.querySelector( '[data-imprinta-message]' ),
	};

	let state = JSON.parse( root.dataset.imprintaState );
	let looping = false;
	let busy = false;
	let stop = null;

	const token = () => window.sessionStorage.getItem( TOKEN_KEY ) ?? undefined;

	// Without a message, a failure names the button that is shown: Resume
	// while a scan is active, otherwise Start scan.
	const announce = ( text ) => {
		el.message.textContent = text || ( state.active ? strings.failed : strings.notStarted );
	};

	// Shows the controls that fit the state. When the focused control was
	// hidden or replaced, focus moves to the next sensible one.
	const controls = () => {
		const focused = root.contains( document.activeElement ) ? document.activeElement : null;
		el.form.hidden = state.active;
		el.pause.hidden = ! ( state.active && looping );
		el.resume.hidden = ! state.active || looping;
		el.cancel.hidden = ! state.active;
		for ( const [ button, action ] of [ [ el.pause, 'pause' ], [ el.cancel, 'cancel' ] ] ) {
			if ( action === stop || busy ) {
				button.setAttribute( 'aria-disabled', 'true' );
			} else {
				button.removeAttribute( 'aria-disabled' );
			}
		}
		root.setAttribute( 'aria-busy', busy || looping ? 'true' : 'false' );

		if ( focused && ( ! root.contains( focused ) || ! shown( focused ) ) ) {
			[ el.pause, el.resume, el.start ].find( shown )?.focus();
		}
	};

	// Replaces what needs attention and the counts. Focus on one of their
	// links goes to the same link in the new HTML, or to the first heading
	// when it is gone. Links to the same page are told apart by where they
	// sit: a list entry, a table row or a paragraph, each of which may go.
	const summarise = ( html ) => {
		const place = ( link ) => link.closest( 'li, tr, p' )?.tagName;
		const focused = el.summary.contains( document.activeElement ) ? document.activeElement : null;
		const from = focused && place( focused );
		el.summary.innerHTML = html;
		if ( focused ) {
			const same = [ ...el.summary.querySelectorAll( 'a' ) ].find( ( link ) => link.href === focused.href && place( link ) === from );
			( same ?? el.summary.querySelector( 'h2' ) )?.focus();
		}
	};

	const show = ( data, speak = true ) => {
		state = data;
		if ( data.token ) {
			window.sessionStorage.setItem( TOKEN_KEY, data.token );
		}
		el.job.innerHTML = data.html;
		if ( data.summary ) {
			summarise( data.summary );
		}
		if ( speak ) {
			announce( data.message );
		}
		controls();
	};

	const fail = ( error ) => {
		if ( error.scan ) {
			show( error.scan, false );
		}
		announce( error.message );
	};

	// One request outside the batch loop (start, resume, pause, cancel).
	const request = async ( url, body ) => {
		busy = true;
		controls();
		try {
			show( await post( root, url, body ) );
			return true;
		} catch ( error ) {
			fail( error );
			return false;
		} finally {
			busy = false;
			controls();
		}
	};

	// Runs batches until the scan stops running, or Pause or Cancel was
	// pressed: those wait for the current batch, then are sent.
	const loop = async () => {
		looping = true;
		controls();
		try {
			while ( 'running' === state.state && ! stop ) {
				const before = state;
				const data = await post( root, urls.batch, { token: token() } );
				// The bar and counts update every batch; the live region speaks
				// only on a state change (the final report) or every 10 %.
				show( data, data.state !== before.state || Math.floor( data.progress / 10 ) !== Math.floor( before.progress / 10 ) );
			}
		} catch ( error ) {
			fail( error );
		} finally {
			looping = false;
		}

		const requested = stop;
		stop = null;
		if ( 'pause' === requested && 'running' === state.state ) {
			await request( urls.pause, { token: token() } );
		} else if ( 'cancel' === requested && state.active ) {
			await request( urls.cancel );
		} else {
			controls();
		}
	};

	const actions = {
		async start() {
			const scope = root.querySelector( 'input[name="imprinta-scope"]:checked' )?.value;
			announce( strings.starting );
			if ( await request( urls.start, { scope } ) ) {
				loop();
			}
		},
		async resume() {
			if ( await request( urls.resume, token() ? { token: token() } : {} ) ) {
				loop();
			}
		},
		pause() {
			if ( looping ) {
				stop = 'pause';
				announce( strings.pausing );
				controls();
			} else {
				request( urls.pause, { token: token() } );
			}
		},
		cancel() {
			if ( looping ) {
				stop = 'cancel';
				announce( strings.cancelling );
				controls();
			} else {
				request( urls.cancel );
			}
		},
	};

	root.addEventListener( 'click', ( event ) => {
		const button = event.target.closest?.( 'button' );
		if ( ! button || busy || 'true' === button.getAttribute( 'aria-disabled' ) ) {
			return;
		}

		if ( button === el.start ) {
			actions.start();
		} else if ( button === el.resume ) {
			actions.resume();
		} else if ( button === el.pause ) {
			actions.pause();
		} else if ( button === el.cancel ) {
			actions.cancel();
		}
	} );

	// A link to a scan scope that is already the page's URL only jumps to the
	// form, without a reload: select its scope here too. It starts nothing.
	el.summary.addEventListener( 'click', ( event ) => {
		const link = event.target.closest?.( 'a' );
		const scope = link && new URL( link.href ).searchParams.get( 'imprinta_scope' );
		const radio = [ ...el.form.querySelectorAll( 'input[name="imprinta-scope"]' ) ].find( ( input ) => input.value === scope );
		if ( radio && ! ( event.ctrlKey || event.metaKey || event.shiftKey ) ) {
			radio.checked = true;
		}
	} );

	controls();
	// A reloaded tab that drove the scan carries on with its own token.
	if ( 'running' === state.state && token() ) {
		loop();
	}

	return actions;
}

document.querySelectorAll( ROOT ).forEach( scanPage );
