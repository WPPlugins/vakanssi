/**
 * Support report card: copy-to-clipboard and download-as-.txt.
 *
 * Both actions read the rendered textarea's value — there is no server round
 * trip, so the report the user sends is exactly what they see.
 */
( function () {
	'use strict';

	var strings = window.vakanssiSupportReport || {};

	function ready( fn ) {
		if ( 'loading' !== document.readyState ) {
			fn();
		} else {
			document.addEventListener( 'DOMContentLoaded', fn );
		}
	}

	ready( function () {
		var textarea = document.getElementById( 'vakanssi-support-report' );
		if ( ! textarea ) {
			return;
		}

		var copyBtn = document.querySelector( '[data-vakanssi-support-copy]' );
		var dlBtn = document.querySelector( '[data-vakanssi-support-download]' );
		var feedback = document.querySelector( '.vakanssi-report__feedback' );

		function say( message ) {
			if ( feedback ) {
				feedback.textContent = message || '';
			}
		}

		function legacyCopy() {
			textarea.focus();
			textarea.select();
			try {
				return document.execCommand( 'copy' );
			} catch ( e ) {
				return false;
			}
		}

		if ( copyBtn ) {
			copyBtn.addEventListener( 'click', function () {
				var text = textarea.value;
				if ( navigator.clipboard && navigator.clipboard.writeText ) {
					navigator.clipboard.writeText( text ).then(
						function () {
							say( strings.copied || 'Copied.' );
						},
						function () {
							say( legacyCopy() ? strings.copied : strings.copyFail );
						}
					);
				} else {
					say( legacyCopy() ? strings.copied : strings.copyFail );
				}
			} );
		}

		if ( dlBtn ) {
			dlBtn.addEventListener( 'click', function () {
				var now = new Date();
				var stamp =
					now.getFullYear() +
					pad( now.getMonth() + 1 ) +
					pad( now.getDate() );
				var base = strings.filename || 'vakanssi-support';
				var name = base + '-' + stamp + '.txt';

				var blob = new Blob( [ textarea.value ], {
					type: 'text/plain;charset=utf-8',
				} );
				var url = URL.createObjectURL( blob );
				var a = document.createElement( 'a' );
				a.href = url;
				a.download = name;
				document.body.appendChild( a );
				a.click();
				document.body.removeChild( a );
				URL.revokeObjectURL( url );
			} );
		}

		function pad( n ) {
			return ( n < 10 ? '0' : '' ) + n;
		}
	} );
} )();
