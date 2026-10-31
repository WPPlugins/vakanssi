/**
 * Settings -> Pipeline: progressive enhancement for the stage editor.
 *
 * Everything here is optional. With JavaScript off the editor still works: the
 * per-row "Order" number decides the order, and the blank row at the bottom
 * adds a stage. This file hides those two fallbacks and puts arrows and an
 * "Add stage" button in their place, keeps the "Entry" badge on whichever row
 * is first, and warns before a retype restates the people already standing in
 * a stage.
 *
 * The handler orders rows by their `position` value, never by input index, so
 * moving a row only has to rewrite the numbers - no re-indexing of every
 * `stages[i][...]` name.
 *
 * @package Vakanssi
 */
( function () {
	'use strict';

	var strings = window.vakanssiPipelineSettings || {};

	function ready( fn ) {
		if ( 'loading' !== document.readyState ) {
			fn();
		} else {
			document.addEventListener( 'DOMContentLoaded', fn );
		}
	}

	ready( function () {
		var body = document.querySelector( '.vakanssi-stages-body' );
		if ( ! body ) {
			return;
		}

		var template = body.querySelector( '.vakanssi-stage-row--blank' );
		var addWrap = document.querySelector( '.vakanssi-stages-add' );
		var addButton = document.getElementById( 'vakanssi-add-stage' );
		// Names are grouped by index, so a cloned row needs one nobody else
		// holds. Rows can be added but never removed here (delete is a
		// checkbox, applied on save), so a high-water mark is enough.
		var nextIndex = body.querySelectorAll( 'tr' ).length;

		function rows() {
			return Array.prototype.slice.call(
				body.querySelectorAll( '.vakanssi-stage-row:not(.vakanssi-stage-row--blank)' )
			);
		}

		/**
		 * Rewrite the order numbers and move the Entry badge to row one.
		 *
		 * The badge is not decoration: position one is where every new
		 * application lands, so an operator reordering rows has to be able to
		 * see that they just changed where arrivals go.
		 */
		function resequence() {
			rows().forEach( function ( row, i ) {
				var position = row.querySelector( '.vakanssi-stage-row__position' );
				if ( position ) {
					position.value = ( i + 1 ) * 10;
				}
				var entry = row.querySelector( '.vakanssi-stage-row__entry' );
				if ( entry ) {
					entry.hidden = 0 !== i;
				}
			} );
			syncEntryType();
		}

		/**
		 * The first stage that will be saved has to be Open.
		 *
		 * New applications land there, so StageService::save_stages() refuses a
		 * Won or Lost stage at the top, and the page it returns to has lost every
		 * other edit. Native validation stops the submit here instead, on the
		 * Type field that needs changing, and the note under it says why. "The
		 * first stage that will be saved" skips rows ticked for deletion and
		 * new rows left unnamed, because the server drops both before it looks.
		 */
		function syncEntryType() {
			var found = false;
			rows().forEach( function ( row ) {
				var select = row.querySelector( '.vakanssi-stage-row__typeselect' );
				var error = row.querySelector( '.vakanssi-stage-row__typeerror' );
				var box = row.querySelector( 'input[type="checkbox"][name$="[delete]"]' );
				var id = row.querySelector( 'input[name$="[id]"]' );
				var name = row.querySelector( 'input[type="text"]' );
				var isNew = ! ( id && parseInt( id.value, 10 ) > 0 );
				var saved = ! ( box && box.checked ) && ! ( isNew && ! ( name && /\S/.test( name.value ) ) );

				var bad = saved && ! found && !! select && 'open' !== select.value;
				if ( saved ) {
					found = true;
				}

				if ( select ) {
					select.setCustomValidity( bad ? strings.entryType || ' ' : '' );
					if ( bad && error ) {
						select.setAttribute( 'aria-invalid', 'true' );
						select.setAttribute( 'aria-describedby', error.id );
					} else {
						select.removeAttribute( 'aria-invalid' );
						select.removeAttribute( 'aria-describedby' );
					}
				}
				if ( error ) {
					error.hidden = ! bad;
				}
			} );
		}

		/**
		 * Say what retyping this stage will do to the people already in it.
		 *
		 * @param {HTMLSelectElement} select The row's type control.
		 */
		function warnOnRetype( select ) {
			var row = select.closest( '.vakanssi-stage-row' );
			var warn = row && row.querySelector( '.vakanssi-stage-row__warn' );
			if ( ! warn ) {
				return;
			}

			var count = parseInt( row.getAttribute( 'data-count' ), 10 ) || 0;
			var was = select.getAttribute( 'data-was' );
			var template_ = strings[ select.value ];

			if ( ! count || select.value === was || ! template_ ) {
				warn.hidden = true;
				warn.textContent = '';
				return;
			}

			warn.textContent = template_.replace( '%s', count );
			warn.hidden = false;
		}

		// Arrows replace the order numbers.
		rows().forEach( function ( row ) {
			var position = row.querySelector( '.vakanssi-stage-row__position' );
			if ( position ) {
				// Kept in the POST, taken out of the layout: it is still the
				// field the handler reads.
				position.type = 'hidden';
			}
			var moves = row.querySelector( '.vakanssi-stage-row__moves' );
			if ( moves ) {
				moves.hidden = false;
			}
		} );

		body.addEventListener( 'click', function ( event ) {
			var button = event.target.closest ? event.target.closest( '.vakanssi-stage-move' ) : null;
			if ( ! button ) {
				return;
			}
			var row = button.closest( '.vakanssi-stage-row' );
			var up = 'up' === button.getAttribute( 'data-dir' );
			var sibling = up ? row.previousElementSibling : row.nextElementSibling;

			// Never step onto the hidden blank template row at the bottom.
			while ( sibling && sibling.classList.contains( 'vakanssi-stage-row--blank' ) ) {
				sibling = up ? sibling.previousElementSibling : sibling.nextElementSibling;
			}
			if ( ! sibling ) {
				return;
			}

			if ( up ) {
				body.insertBefore( row, sibling );
			} else {
				body.insertBefore( sibling, row );
			}
			resequence();
			button.focus();
			row.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		} );

		body.addEventListener( 'change', function ( event ) {
			if ( event.target.classList && event.target.classList.contains( 'vakanssi-stage-row__typeselect' ) ) {
				warnOnRetype( event.target );
				syncEntryType();
			}
		} );

		/**
		 * An existing stage must keep a name unless its Delete box is ticked.
		 *
		 * The server refuses such a save too (StageService::save_stages()), but
		 * only after the round trip, and the page it returns to has lost every
		 * other edit on the screen. Native validation stops the submit here
		 * instead, focuses the field and keeps the rest of the form as typed.
		 * A row added with "Add stage" (id 0) is left alone: unnamed, it is
		 * simply not saved.
		 *
		 * @param {HTMLElement} row A stage row.
		 */
		function syncNameRequired( row ) {
			var id = row.querySelector( 'input[name$="[id]"]' );
			var name = row.querySelector( 'input[type="text"]' );
			if ( ! id || ! name || ! ( parseInt( id.value, 10 ) > 0 ) ) {
				return;
			}
			var box = row.querySelector( 'input[type="checkbox"][name$="[delete]"]' );
			var needed = ! ( box && box.checked );
			name.required = needed;
			if ( needed ) {
				// A name needs one visible character. Spaces, zero-width and
				// other invisible characters alone are no name: the same class
				// as VisibleText::BLANK_CLASS, which the server refuses with.
				// [\s\S], not ".": "." stops at U+2028/U+2029. The browser's
				// Unicode tables can be newer than PHP's PCRE, so a format
				// character added since (U+0890, U+13439...) may differ.
				name.setAttribute( 'pattern', '[\\s\\S]*[^\\s\\p{Z}\\p{Cc}\\p{Cf}\\u115F\\u1160\\u3164\\uFFA0\\u2800\\u034F\\u17B4\\u17B5\\u180B-\\u180F\\uFE00-\\uFE0F\\u{E0000}-\\u{E0FFF}][\\s\\S]*' );
			} else {
				name.removeAttribute( 'pattern' );
				name.setCustomValidity( '' );
			}
		}

		rows().forEach( syncNameRequired );

		body.addEventListener(
			'invalid',
			function ( event ) {
				var name = event.target;
				if ( 'text' === name.type && strings.unnamed && ( name.validity.valueMissing || name.validity.patternMismatch ) ) {
					name.setCustomValidity( strings.unnamed );
				}
			},
			true
		);

		body.addEventListener( 'input', function ( event ) {
			if ( 'text' === event.target.type ) {
				event.target.setCustomValidity( '' );
				// Naming a new row is what makes it a stage the save keeps.
				syncEntryType();
			}
		} );

		// Ticking Delete dims the row, so the consequence of the save is visible
		// before it happens rather than after.
		body.addEventListener( 'change', function ( event ) {
			var box = event.target;
			if ( 'checkbox' !== box.type || ! box.name || -1 === box.name.indexOf( '[delete]' ) ) {
				return;
			}
			var row = box.closest( '.vakanssi-stage-row' );
			if ( row ) {
				row.classList.toggle( 'is-deleting', box.checked );
				syncNameRequired( row );
				syncEntryType();
			}
		} );

		// "Add stage" clones the blank row the no-JS path uses. Which of the two
		// is visible is settled in CSS off the body's js/no-js class, not here,
		// so neither flashes before this file runs.
		if ( template && addWrap && addButton ) {
			addButton.addEventListener( 'click', function () {
				var clone = template.cloneNode( true );
				// Dropping the class is what makes the clone visible: the
				// blank row is hidden by `body.js .vakanssi-stage-row--blank`.
				clone.classList.remove( 'vakanssi-stage-row--blank' );

				var index = nextIndex;
				nextIndex += 1;
				Array.prototype.forEach.call( clone.querySelectorAll( '[name]' ), function ( field ) {
					field.name = field.name.replace( /^stages\[\d+\]/, 'stages[' + index + ']' );
				} );

				var position = clone.querySelector( '.vakanssi-stage-row__position' );
				if ( position ) {
					position.type = 'hidden';
				}
				// The note's id must stay unique, or aria-describedby on this
				// row would point at the template's copy.
				var typeError = clone.querySelector( '.vakanssi-stage-row__typeerror' );
				if ( typeError ) {
					typeError.id = 'vakanssi-stage-typeerror-' + index;
				}
				var moves = clone.querySelector( '.vakanssi-stage-row__moves' );
				if ( moves ) {
					moves.hidden = false;
				}

				body.insertBefore( clone, template );
				resequence();

				var name = clone.querySelector( 'input[type="text"]' );
				if ( name ) {
					name.focus();
				}

				// Neither cloning a row nor moving one fires a native input
				// event, so the unsaved-changes guard would not know the form
				// had changed.
				clone.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			} );
		}

		resequence();
	} );
}() );
