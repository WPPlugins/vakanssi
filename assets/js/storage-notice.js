/**
 * Storage notice: the "Copy rule" and "Copy a note for your host" buttons.
 *
 * Each button names the element holding its text (data-vakanssi-copy) and a
 * live region for the result (data-vakanssi-copy-status). The buttons render
 * hidden, so a browser without JavaScript shows only the disclosure widgets
 * that hold the same text; this script reveals them. When copying fails,
 * the widget holding the text opens so it can be selected by hand.
 */
( function () {
	'use strict';

	function ready( fn ) {
		if ( 'loading' !== document.readyState ) {
			fn();
		} else {
			document.addEventListener( 'DOMContentLoaded', fn );
		}
	}

	function textOf( source ) {
		return 'TEXTAREA' === source.tagName ? source.value : source.textContent;
	}

	function legacyCopy( text ) {
		var area = document.createElement( 'textarea' );
		area.value = text;
		area.setAttribute( 'readonly', '' );
		area.style.position = 'fixed';
		area.style.top = '-1000px';
		document.body.appendChild( area );
		area.select();
		var ok = false;
		try {
			ok = document.execCommand( 'copy' );
		} catch ( e ) {
			ok = false;
		}
		document.body.removeChild( area );
		return ok;
	}

	function bind( button ) {
		var source = document.getElementById(
			button.getAttribute( 'data-vakanssi-copy' )
		);
		if ( ! source ) {
			return;
		}
		var status = document.getElementById(
			button.getAttribute( 'data-vakanssi-copy-status' )
		);

		function say( ok ) {
			if ( status ) {
				status.textContent = ok
					? button.getAttribute( 'data-copied' ) || ''
					: button.getAttribute( 'data-failed' ) || '';
			}
			if ( ! ok ) {
				var details = source.closest ? source.closest( 'details' ) : null;
				if ( details ) {
					details.open = true;
				}
			}
		}

		button.style.display = '';
		button.addEventListener( 'click', function () {
			var text = textOf( source );
			if (
				window.navigator.clipboard &&
				window.navigator.clipboard.writeText
			) {
				window.navigator.clipboard.writeText( text ).then(
					function () {
						say( true );
					},
					function () {
						say( legacyCopy( text ) );
					}
				);
			} else {
				say( legacyCopy( text ) );
			}
		} );
	}

	ready( function () {
		var buttons = document.querySelectorAll( '[data-vakanssi-copy]' );
		for ( var i = 0; i < buttons.length; i++ ) {
			bind( buttons[ i ] );
		}
	} );
} )();
