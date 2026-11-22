/**
 * "Copy LinkedIn link" on the jobs list and in the Job details box.
 *
 * Each control is a real link to the job's tracked URL (see
 * LinkedInLink::control()), so with no script it can still be copied from the
 * browser's own link menu. With script, a click copies the URL and says
 * "Link copied" in a polite live region beside it. When the clipboard is not
 * available (an insecure origin, a refused permission), a read-only field
 * holding the URL appears, focused and selected, to copy by hand.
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

	function showField( link ) {
		var field = link.parentNode.querySelector( '.vakanssi-linkedin-link__field' );
		if ( ! field ) {
			field = document.createElement( 'input' );
			field.type = 'text';
			field.readOnly = true;
			field.className = 'regular-text vakanssi-linkedin-link__field';
			field.value = link.getAttribute( 'href' ) || '';
			field.setAttribute( 'aria-label', link.getAttribute( 'data-field-label' ) || '' );
			link.parentNode.appendChild( field );
		}
		field.focus();
		field.select();
	}

	function copy( link, status ) {
		var url = link.getAttribute( 'href' ) || '';
		var clipboard = window.navigator.clipboard;
		if ( ! clipboard || 'function' !== typeof clipboard.writeText ) {
			showField( link );
			return;
		}
		clipboard.writeText( url ).then(
			function () {
				status.textContent = link.getAttribute( 'data-copied' ) || '';
				window.clearTimeout( status.vakanssiTimer );
				status.vakanssiTimer = window.setTimeout( function () {
					status.textContent = '';
				}, 4000 );
			},
			function () {
				showField( link );
			}
		);
	}

	function bind( link ) {
		if ( link.hasAttribute( 'data-vakanssi-bound' ) ) {
			return;
		}
		link.setAttribute( 'data-vakanssi-bound', '1' );
		link.setAttribute( 'role', 'button' );

		// In the page before any click, so a screen reader is already
		// watching it when the message arrives.
		var status = document.createElement( 'span' );
		status.className = 'vakanssi-linkedin-link__status';
		status.setAttribute( 'aria-live', 'polite' );
		status.style.marginInlineStart = '0.5em';
		link.parentNode.insertBefore( status, link.nextSibling );

		link.addEventListener( 'click', function ( event ) {
			// A modified click keeps the link's own behaviour (new tab,
			// new window), so the tracked URL can still be opened.
			if ( event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || ( event.button && 0 !== event.button ) ) {
				return;
			}
			event.preventDefault();
			copy( link, status );
		} );
		// A link answers Enter only; as a button it answers Space too.
		link.addEventListener( 'keydown', function ( event ) {
			if ( ' ' === event.key ) {
				event.preventDefault();
				copy( link, status );
			}
		} );
	}

	ready( function () {
		var links = document.querySelectorAll( '[data-vakanssi-linkedin-link]' );
		for ( var i = 0; i < links.length; i++ ) {
			bind( links[ i ] );
		}
	} );
}() );
