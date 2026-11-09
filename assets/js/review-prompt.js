/**
 * The review request's three links, without a page reload.
 *
 * Each link carries, in data-record, the nonce-checked admin-post URL that
 * records its answer. Here that query goes to admin-ajax instead and the
 * notice hides. "Leave a review" still opens wordpress.org in its new tab;
 * the other two stay on this screen. If the answer is not saved (an expired
 * nonce, a network error) the notice comes back so it can be answered again.
 */
( function () {
	'use strict';

	var settings = window.vakanssiReviewPrompt || {};
	var notice = document.getElementById( 'vakanssi-review-prompt' );

	if ( ! notice || ! settings.ajaxUrl || ! window.fetch ) {
		return;
	}

	notice.addEventListener( 'click', function ( event ) {
		var link = event.target && event.target.closest ? event.target.closest( 'a[data-record]' ) : null;
		if ( ! link ) {
			return;
		}

		if ( '_blank' !== link.getAttribute( 'target' ) ) {
			event.preventDefault();
		}

		var query = link.getAttribute( 'data-record' ).split( '?' )[ 1 ] || '';
		var hadFocus = notice.contains( notice.ownerDocument.activeElement );
		notice.hidden = true;

		// Focus left inside a hidden notice is lost: hand it to the page title.
		// The title is not a control, so it shows no focus ring, and it stops
		// being focusable once focus moves on.
		var heading = document.querySelector( '.wrap h1' );
		if ( hadFocus && heading ) {
			heading.setAttribute( 'tabindex', '-1' );
			heading.style.outline = 'none';
			heading.addEventListener( 'blur', function () {
				heading.removeAttribute( 'tabindex' );
				heading.style.outline = '';
			}, { once: true } );
			heading.focus();
		}

		window.fetch( settings.ajaxUrl + '?' + query, { credentials: 'same-origin' } )
			.then( function ( response ) {
				return response.ok ? response.json() : null;
			} )
			.then( function ( body ) {
				if ( body && body.success ) {
					notice.parentNode.removeChild( notice );
				} else {
					notice.hidden = false;
				}
			} )
			.catch( function () {
				notice.hidden = false;
			} );
	} );
}() );
