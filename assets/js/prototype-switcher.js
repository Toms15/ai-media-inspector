/* PROTOTYPE (branch prototype/how-it-works, never merged): variant switcher. */
( function () {
	'use strict';

	var bar = document.querySelector( '.aimi-proto-switcher' );
	if ( bar ) {
		var variants = JSON.parse( bar.getAttribute( 'data-variants' ) || '[]' );
		var current = variants.indexOf( bar.getAttribute( 'data-current' ) );

		var go = function ( step ) {
			var next = variants[ ( current + step + variants.length ) % variants.length ];
			var url = new URL( window.location.href );
			url.searchParams.set( 'variant', next );
			url.hash = '';
			window.location.assign( url.toString() );
		};

		bar.querySelector( '.aimi-proto-switcher__prev' ).addEventListener( 'click', function () {
			go( -1 );
		} );
		bar.querySelector( '.aimi-proto-switcher__next' ).addEventListener( 'click', function () {
			go( 1 );
		} );

		document.addEventListener( 'keydown', function ( event ) {
			if ( event.altKey || event.ctrlKey || event.metaKey || event.shiftKey || event.defaultPrevented ) {
				return;
			}
			var el = event.target;
			if ( el && ( el.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test( el.tagName ) ) ) {
				return;
			}
			if ( 'ArrowLeft' === event.key ) {
				event.preventDefault();
				go( -1 );
			} else if ( 'ArrowRight' === event.key ) {
				event.preventDefault();
				go( 1 );
			}
		} );
	}

	// Variant D: expand / collapse every detail.
	var toggle = document.querySelector( '[data-aimi-toggle-all]' );
	if ( toggle ) {
		toggle.addEventListener( 'click', function () {
			var all = document.querySelectorAll( '.aimi-proto--d .aimi-proto-details' );
			var open = Array.prototype.some.call( all, function ( d ) {
				return ! d.open;
			} );
			Array.prototype.forEach.call( all, function ( d ) {
				d.open = open;
			} );
			toggle.textContent = open ? toggle.getAttribute( 'data-collapse' ) || 'Collapse all' : toggle.getAttribute( 'data-expand' ) || 'Expand all';
		} );
	}
} )();
