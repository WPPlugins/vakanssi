/**
 * Resubmit an import batch form after a short pause.
 *
 * An import runs in batches: each request processes a slice, redirects back, and
 * the next slice needs another submit. This does that submit so an admin does
 * not have to sit clicking "Continue import" until it finishes. With JavaScript
 * off the button is still there and the flow still completes, just manually.
 *
 * The form id arrives from PHP via wp_localize_script(), because it differs per
 * source (the CSV importer has one form; the rival-plugin importer has one per
 * source key).
 */
( function () {
	'use strict';

	var settings = window.vakanssiImportAutoContinue || {};
	var formId = settings.formId || '';

	if ( ! formId ) {
		return;
	}

	var delay = parseInt( settings.delay, 10 );
	if ( isNaN( delay ) || delay < 0 ) {
		delay = 300;
	}

	window.setTimeout( function () {
		var form = document.getElementById( formId );
		if ( form ) {
			form.submit();
		}
	}, delay );
}() );
