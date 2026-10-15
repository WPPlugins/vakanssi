/**
 * Candidate inbox behaviours.
 *
 * Confirms before a bulk "Delete permanently" action runs, showing how many
 * applications (and their CVs/history) will be removed. Also confirms before
 * every bulk "Move to: <stage>" into a won/lost stage — a candidate-facing
 * outcome — stating whether those candidates will be emailed. When the stage's
 * email (reject for lost, offer for won) is turned off, the confirm says so
 * plainly so a silent hire/reject can't happen unnoticed. Any other bulk
 * action is never intercepted.
 */
( function () {
	'use strict';

	document.addEventListener( 'submit', function ( e ) {
		var form = e.target;
		if ( ! form.querySelector || ! form.querySelector( 'input[name="application[]"]' ) ) {
			return;
		}
		var action = '';
		[ 'action', 'action2' ].forEach( function ( name ) {
			var sel = form.querySelector( 'select[name="' + name + '"]' );
			if ( sel && sel.value && '-1' !== sel.value ) {
				action = sel.value;
			}
		} );
		if ( ! action ) {
			return;
		}
		var count = form.querySelectorAll( 'input[name="application[]"]:checked' ).length;
		if ( count < 1 ) {
			return;
		}

		if ( 'delete' === action ) {
			var tmpl = ( window.vakanssiCandidates && window.vakanssiCandidates.confirmDelete ) || 'Delete %d?';
			if ( ! window.confirm( tmpl.replace( '%d', count ) ) ) {
				e.preventDefault();
			}
			return;
		}

		var moveMatch = action.match( /^move_(\d+)$/ );
		if ( moveMatch ) {
			var cfg = window.vakanssiCandidates || {};
			var stage = ( cfg.emailStages || {} )[ moveMatch[ 1 ] ];
			if ( stage ) {
				var msg;
				if ( 'open' === stage.type ) {
					// Only present when something actually emails on entry (a
					// `vakanssi/pipeline/stage_emails_on_entry` listener); an
					// ordinary open move never reaches here.
					msg = cfg.confirmMoveOpen;
				} else if ( stage.emails ) {
					msg = 'lost' === stage.type ? cfg.confirmMoveLost : cfg.confirmMoveWon;
				} else {
					msg = 'lost' === stage.type ? cfg.confirmMoveLostSilent : cfg.confirmMoveWonSilent;
				}
				msg = ( msg || 'Move %1$d to %2$s?' ).replace( '%1$d', count ).replace( '%2$s', stage.name );
				if ( ! window.confirm( msg ) ) {
					e.preventDefault();
				}
			}
		}
	} );

	// Filter bar: auto-submit on select/checkbox change (matches the board's
	// instant filtering), and clear the search field via its × button.
	document.addEventListener( 'change', function ( e ) {
		var t = e.target;
		if ( t && t.classList && t.classList.contains( 'vakanssi-autosubmit' ) && t.form ) {
			t.form.submit();
		}
	} );

	document.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest ? e.target.closest( '[data-vakanssi-clear]' ) : null;
		if ( ! btn || ! btn.form ) { return; }
		var input = btn.form.querySelector( '.vakanssi-search' );
		if ( input ) { input.value = ''; }
		btn.form.submit();
	} );
}() );
