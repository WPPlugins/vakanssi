/**
 * Settings-screen guard: warn before navigating away with unsaved changes,
 * and put the Save button into a pending state on submit.
 *
 * Watches every per-tab settings form: the ones posting to options.php, plus
 * any form that opts in with `data-vakanssi-guard`. That opt-in exists because
 * the Pipeline tab posts to admin-post.php instead, so it sat outside this
 * guard entirely — you could rename six stages, switch tab, and lose the lot
 * with no warning. It is an opt-in rather than a blanket match on
 * admin-post.php because a tab can hold several small action forms (send a
 * test email, and so on) that would then warn about nothing.
 *
 * Two dirty sources bypass native input events and are handled explicitly:
 * the company-logo media picker (sets a hidden input programmatically — we
 * watch its buttons) and the CodeMirror CSS editor (dispatches the custom
 * `vakanssi:dirty` event from its change handler, see Admin::enqueue_assets).
 *
 * No dependencies; loaded only on the Settings screen.
 *
 * @package Vakanssi
 */
( function () {
	'use strict';

	var forms = document.querySelectorAll(
		'.vakanssi-settings-screen form[action$="options.php"], .vakanssi-settings-screen form[data-vakanssi-guard]'
	);
	if ( ! forms.length ) {
		return;
	}

	var dirty = false;

	function markDirty() {
		dirty = true;
	}

	forms.forEach( function ( form ) {
		form.addEventListener( 'input', markDirty );
		form.addEventListener( 'change', markDirty );
		form.addEventListener( 'submit', function () {
			dirty = false;

			var btn = form.querySelector( '.hp-set-savebar input[type="submit"]' );
			if ( ! btn ) {
				return;
			}
			// Disable on the next tick so the click still submits the form
			// (a disabled control is excluded from the POST).
			window.setTimeout( function () {
				btn.disabled = true;
				if ( window.vakanssiSettingsGuard && window.vakanssiSettingsGuard.saving ) {
					btn.value = window.vakanssiSettingsGuard.saving;
				}
			}, 0 );
		} );
	} );

	// The logo picker writes a hidden input via wp.media — no input event.
	document.addEventListener( 'click', function ( event ) {
		if ( event.target.closest && event.target.closest( '#vakanssi-logo-choose, #vakanssi-logo-remove' ) ) {
			markDirty();
		}
	} );

	// The CodeMirror CSS editor announces edits itself.
	document.addEventListener( 'vakanssi:dirty', markDirty );

	window.addEventListener( 'beforeunload', function ( event ) {
		if ( ! dirty ) {
			return;
		}
		// Browsers show their own generic message; both lines are required
		// for cross-browser support.
		event.preventDefault();
		event.returnValue = '';
	} );
}() );
