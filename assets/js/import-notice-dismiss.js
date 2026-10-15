/**
 * Remember that an admin dismissed the "you have importable data" notice.
 *
 * Core's dismiss button only hides the notice for the current page load, so
 * without this the notice returns on the next screen and keeps returning. The
 * POST records the dismissal server-side.
 *
 * The listener sits on the notice rather than the button because core injects
 * that button after this script runs, so there is nothing to bind to yet; the
 * click is caught as it bubbles.
 */
( function () {
	'use strict';

	var settings = window.vakanssiImportNotice || {};
	var notice = document.getElementById( 'vakanssi-import-notice' );

	if ( ! notice || ! settings.action || ! settings.nonce ) {
		return;
	}

	notice.addEventListener( 'click', function ( event ) {
		if ( ! event.target || ! event.target.classList.contains( 'notice-dismiss' ) ) {
			return;
		}
		if ( ! window.fetch || ! settings.ajaxUrl ) {
			return;
		}
		window.fetch( settings.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: 'action=' + encodeURIComponent( settings.action ) +
				'&_ajax_nonce=' + encodeURIComponent( settings.nonce ),
		} );
	} );
}() );
