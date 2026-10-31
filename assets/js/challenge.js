/**
 * Apply-form glue for an anti-spam widget the vendor script renders itself.
 *
 * Enqueued (in the footer, without defer) next to the vendor script by a
 * provider that renders from data-* attributes. It names no vendor: the widget
 * markup points its callbacks at the two globals below, and a widget that
 * carries data-vakanssi-compact-below gets the vendor's compact size when its
 * column is narrower than that many pixels.
 *
 * Why it exists: an invisible widget that fails (an unsupported browser, a
 * network error, a challenge it will not pass) used to leave the applicant
 * with nothing to complete and, on submit, an instruction they could not
 * follow. A failure now shows an inline notice by the submit button. The
 * notice goes away again when a later attempt produces a token.
 *
 * Order matters for the size: this file runs as the parser reaches the
 * footer, after the form markup and before any deferred vendor script reads
 * the widget's attributes.
 *
 * @package Vakanssi
 */
( function () {
	'use strict';

	var cfg = window.vakanssiChallenge || {};
	var i18n = cfg.i18n || {};

	function widgets() {
		return Array.prototype.slice.call( document.querySelectorAll( '[data-vakanssi-challenge]' ) );
	}

	/**
	 * Whether the vendor has put a token into this widget's response field.
	 *
	 * @param {HTMLElement} widget The widget container.
	 * @return {boolean} True once a token is there.
	 */
	function hasToken( widget ) {
		var fields = widget.querySelectorAll( 'input[name], textarea[name]' );
		for ( var i = 0; i < fields.length; i++ ) {
			if ( fields[ i ].value ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Show or remove the failure notice in one form.
	 *
	 * Inserted once and then left in place. Unlike a notice that answers a
	 * click, these failures arrive from the vendor on its own schedule
	 * (Turnstile retries by itself), and a role="alert" that is re-inserted
	 * on every retry would be announced again and again.
	 *
	 * @param {HTMLFormElement} form The apply form.
	 * @param {boolean}         show Whether the notice should be there.
	 */
	function notice( form, show ) {
		var el = form.querySelector( '[data-vakanssi-challenge-notice]' );
		if ( el && show ) {
			return;
		}
		if ( el ) {
			el.parentNode.removeChild( el );
		}
		if ( ! show ) {
			return;
		}
		el = document.createElement( 'div' );
		el.className = 'vakanssi-notice vakanssi-notice--error';
		el.setAttribute( 'role', 'alert' );
		el.setAttribute( 'data-vakanssi-challenge-notice', '1' );
		var p = document.createElement( 'p' );
		p.textContent = i18n.failed || 'The anti-spam check could not run in this browser. Turn off any content blocker for this site or try another browser, then submit again.';
		el.appendChild( p );
		// Before the submit row, never inside it: the row is a <p>, and a
		// block notice inside a paragraph inherits the theme's paragraph rules.
		var button = form.querySelector( '[type="submit"]' );
		var anchor = button ? ( button.closest && button.closest( '.vakanssi-submit' ) ) || button : null;
		if ( anchor && anchor.parentNode ) {
			anchor.parentNode.insertBefore( el, anchor );
		} else {
			form.appendChild( el );
		}
	}

	/**
	 * The vendors' error and unsupported-browser callback.
	 *
	 * The callback is not told which widget failed, so every form whose
	 * widget has no token yet gets the notice. Returning true tells Turnstile
	 * the error was handled, so it does not also throw.
	 *
	 * @return {boolean} Always true.
	 */
	window.vakanssiChallengeFailed = function () {
		widgets().forEach( function ( widget ) {
			var form = widget.closest ? widget.closest( 'form' ) : null;
			if ( form && ! hasToken( widget ) ) {
				notice( form, true );
			}
		} );
		return true;
	};

	/**
	 * The vendors' success callback: a retry worked, so the notice goes.
	 */
	window.vakanssiChallengeSolved = function () {
		widgets().forEach( function ( widget ) {
			var form = widget.closest ? widget.closest( 'form' ) : null;
			if ( form && hasToken( widget ) ) {
				notice( form, false );
			}
		} );
	};

	/**
	 * Ask for the compact widget where the normal one would not fit.
	 *
	 * Only before the vendor has rendered (an existing data-size is left
	 * alone), and only for a column that has a width at all: a form in a
	 * hidden tab measures 0 and keeps the normal size.
	 */
	function sizeWidgets() {
		widgets().forEach( function ( widget ) {
			var limit = parseInt( widget.getAttribute( 'data-vakanssi-compact-below' ), 10 );
			if ( ! limit || widget.hasAttribute( 'data-size' ) ) {
				return;
			}
			var width = widget.getBoundingClientRect().width;
			if ( width > 0 && width < limit ) {
				widget.setAttribute( 'data-size', 'compact' );
			}
		} );
	}

	sizeWidgets();
}() );
