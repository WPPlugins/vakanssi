/**
 * Vakanssi — Interviews drawer panel (build-free React island).
 *
 * Registers a `vakanssi.pipeline.drawer_panels` filter to add an "Interviews"
 * panel to the pipeline candidate drawer: list existing interviews, schedule a
 * new fixed-time interview, cancel, and reschedule. Invites go out as .ics
 * calendar events.
 *
 * @package Vakanssi
 */
( function ( wp, settings ) {
	'use strict';

	var shared = window.vakanssi || {};

	if ( ! wp || ! wp.element || ! wp.hooks || ! settings || ! shared.api || ! shared.ui ) {
		return;
	}

	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var useRef = wp.element.useRef;
	var __ = wp.i18n.__;
	var Components = wp.components || {};
	var Button = Components.Button || 'button';

	// Shared admin modules (`vakanssi-api` / `vakanssi-ui` dependencies).
	var api = shared.api.request;
	var confirmDialog = shared.ui.confirmDialog;
	var requestConfirm = shared.ui.requestConfirm;
	var sprintfBdi = shared.ui.sprintfBdi;
	var sessionExpiredToast = shared.ui.sessionExpiredToast;

	/**
	 * The datetime-local value is sent to the server AS TYPED, and PHP resolves it
	 * against the site's timezone for the date it falls on.
	 *
	 * This used to convert here, subtracting `settings.tzOffset`
	 * (`get_option( 'gmt_offset' )`, the site's offset TODAY). A browser cannot
	 * know the offset that applies on some other date without the whole timezone
	 * database, so every interview booked across a daylight-saving changeover was
	 * stored an hour from what the recruiter typed: a winter 10:00 entered during
	 * summer became 09:00 in the invite and the .ics, with
	 * nothing anywhere reporting a discrepancy.
	 *
	 * @param {string} localStr Raw `<input type="datetime-local">` value.
	 * @return {string} The same value, or '' when nothing is picked.
	 */
	function localValue( localStr ) {
		return localStr ? String( localStr ) : '';
	}

	// One shared stand-in for "this payload carries no interviews", so the
	// resync effect in InterviewsPanel has a stable identity to compare and does
	// not re-render the panel on every pass through it.
	var NO_INTERVIEWS = [];

	// The same trick for "this form has no off-picker interviewers".
	var NO_EXTRA_PEOPLE = [];

	function statusLabel( status ) {
		var map = {
			scheduled: __( 'Scheduled', 'vakanssi' ),
			canceled: __( 'Canceled', 'vakanssi' ),
			completed: __( 'Completed', 'vakanssi' ),
		};
		// A status with no label here still reads as words, never as its
		// stored token.
		return map[ status ] || __( 'Pending', 'vakanssi' );
	}

	function modeLabel( mode ) {
		var map = {
			video: __( 'Video call', 'vakanssi' ),
			phone: __( 'Phone', 'vakanssi' ),
			onsite: __( 'Onsite', 'vakanssi' ),
		};
		return map[ mode ] || mode;
	}

	/**
	 * The attributed/fallback conflict message for a stale `expected_status`
	 * write (cancel/complete/reschedule, and the update path in submit()),
	 * with the server's own WP_Error message appended after it — same
	 * "explain what happened, then why" idiom as pipeline.js's
	 * handleMoveConflict. Pure + top-level (not nested in InterviewsPanel)
	 * so it's independently smoke-testable without rendering the component.
	 *
	 * When the newer change was this same user's, from another tab, window or device
	 * (`err.conflict.bySelf`), the server's message already says so and is
	 * shown alone: "Updated by <your own name>" would read as a teammate.
	 *
	 * @param {Object} err Decorated rejection from vakanssi.api (`err.conflict` present).
	 * @return {Array} sprintfBdi()-shaped node array — valid `el()` children.
	 */
	function ivConflictNotice( err ) {
		if ( err.conflict.bySelf && err.message ) {
			return [ err.message ];
		}
		var name = err.conflict.changedBy && err.conflict.changedBy.name;
		var lead = name
			? sprintfBdi(
				/* translators: %s: name of the teammate who changed the interview. */
				__( 'Updated by %s; the interview list has been refreshed.', 'vakanssi' ),
				[ name ],
				[ true ]
			)
			: [ __( 'This interview changed on the server; the list has been refreshed.', 'vakanssi' ) ];
		return err.message ? lead.concat( [ ' ' + err.message ] ) : lead;
	}

	/**
	 * A single interview row's inline Reschedule control: a toggle Button that
	 * reveals a datetime-local input + confirm Button. `props.disabled` (the
	 * row's in-flight busy flag) disables both the toggle and the confirm —
	 * the onReschedule handler itself is gated too, so this is feedback, not
	 * the only line of defence.
	 */
	function RescheduleControl( props ) {
		var openState = useState( false );
		var whenState = useState( '' );

		// A new time picked but not confirmed is unsaved work: closing the drawer
		// or stepping to the next candidate would drop it without a word. Reported
		// under its own key (one per row) because this control owns the state, and
		// cleared on unmount, when the row goes away with it.
		var dirtyKey = props.dirtyKey;
		var report = props.setDirty;
		var picked = val( openState ) && '' !== val( whenState );
		useEffect( function () {
			if ( report && dirtyKey ) { report( dirtyKey, picked ); }
		} );
		useEffect( function () {
			return function () {
				if ( report && dirtyKey ) { report( dirtyKey, false ); }
			};
			// eslint-disable-next-line react-hooks/exhaustive-deps
		}, [] );

		if ( ! val( openState ) ) {
			return el( Button, { variant: 'link', isSmall: true, isBusy: props.disabled, disabled: props.disabled, onClick: function () { set( openState )( true ); } }, __( 'Reschedule', 'vakanssi' ) );
		}

		return el( 'span', { className: 'vakanssi-iv-reschedule' },
			el( 'input', {
				type: 'datetime-local',
				value: val( whenState ),
				// This control appears inline in a row, with no visible label of
				// its own, so it needs an accessible name: every other input in
				// the panel has a <label for>, and a screen reader announced this
				// one as an unlabelled datetime field.
				'aria-label': __( 'New date and time', 'vakanssi' ),
				onChange: function ( e ) { set( whenState )( e.target.value ); },
			} ),
			el( Button, {
				variant: 'link',
				isSmall: true,
				disabled: props.disabled,
				onClick: function () {
					var when = localValue( val( whenState ) );
					if ( ! when ) {
						return;
					}
					props.onReschedule( when );
					set( openState )( false );
					set( whenState )( '' );
				},
			}, __( 'Confirm', 'vakanssi' ) ),
			// NOT "Cancel". This dismisses the reschedule editor, and it used to
			// sit inches from the button that calls the interview off and emails
			// the candidate about it, both reading "Cancel" and meaning opposite
			// things. Same idiom as the cancel dialog's "Keep it".
			el( Button, { variant: 'link', isSmall: true, onClick: function () { set( openState )( false ); } }, __( 'Keep current time', 'vakanssi' ) )
		);

		function set( s ) { return s[ 1 ]; }
		function val( s ) { return s[ 0 ]; }
	}

	/**
	 * Existing interviews list with cancel and reschedule actions.
	 * `props.busyIds` (`{ [interviewId]: true }`) marks rows with a lifecycle
	 * write still in flight: their Resend/Cancel/Complete/Edit/Reschedule
	 * actions render disabled (the write-firing ones also isBusy, the same
	 * in-flight feedback idiom as the scheduling form's Save button) so a
	 * double-click or an impatient re-click can't race the first request's own
	 * expected_status — or, for Resend, which sends no expected_status and so
	 * has nothing to race, simply send the invite twice.
	 */
	/**
	 * Whether an interview row can still be edited.
	 *
	 * @param {Object} iv Interview row.
	 * @return {boolean} True for a live row.
	 */
	function isEditable( iv ) {
		var editable = [ 'scheduled' ];
		return -1 !== editable.indexOf( iv.status );
	}

	function InterviewList( props ) {
		var items = props.items || [];
		var busyIds = props.busyIds || {};
		if ( ! items.length ) {
			return el( 'p', { className: 'vakanssi-iv-empty' }, __( 'No interviews yet.', 'vakanssi' ) );
		}

		return el( 'ul', { className: 'vakanssi-iv-list' }, items.map( function ( iv ) {
			var busy = !! busyIds[ iv.id ];
			var meta = [ statusLabel( iv.status ) ];
			if ( iv.when ) {
				meta.push( iv.when );
			}
			if ( iv.mode ) {
				meta.push( modeLabel( iv.mode ) );
			}

			var location = null;
			if ( iv.location ) {
				location = /^https?:\/\//i.test( iv.location )
					? el( 'a', { href: iv.location, target: '_blank', rel: 'noreferrer' }, iv.location )
					: iv.location;
			}

			var interviewers = ( iv.interviewers && iv.interviewers.length )
				? el( 'div', { className: 'vakanssi-iv-meta' },
					__( 'Interviewers:', 'vakanssi' ) + ' ' + iv.interviewers.join( ', ' )
				)
				: null;

			var extraMeta = null;

			return el( 'li', { key: iv.id, className: 'vakanssi-iv-item vakanssi-iv-' + iv.status },
				el( 'div', { className: 'vakanssi-iv-title' }, iv.title || __( 'Interview', 'vakanssi' ) ),
				el( 'div', { className: 'vakanssi-iv-meta' }, meta.join( ' · ' ) ),
				location ? el( 'div', { className: 'vakanssi-iv-meta' }, location ) : null,
				interviewers,
				extraMeta,
				// The row's actions, in their own zone rather than trailing the
				// metadata as loose links. Five same-weight controls used to run
				// together with the destructive one in the MIDDLE of them, so
				// "call this off and email the candidate" sat between "edit" and
				// "reschedule" with nothing to mark it out. Cancel is now last
				// and separated; the rest are ordered by how often they are
				// wanted.
				el( 'div', { className: 'vakanssi-iv-row-actions' },
					// Editable while the interview is still live.
					( settings.canSchedule && isEditable( iv ) )
						? el( Button, { variant: 'link', isSmall: true, disabled: busy, onClick: function () { props.onEdit( iv ); } }, __( 'Edit', 'vakanssi' ) )
						: null,
					( settings.canSchedule && iv.can_reschedule )
						? el( RescheduleControl, { key: 'reschedule', disabled: busy, setDirty: props.setDirty, dirtyKey: 'interviews-reschedule-' + iv.id, onReschedule: function ( when ) { props.onReschedule( iv.id, when, iv.status ); } } )
						: null,
					( settings.canSchedule && 'scheduled' === iv.status )
						? el( Button, { variant: 'link', isSmall: true, isBusy: busy, disabled: busy, onClick: function () { props.onResend( iv.id ); } }, __( 'Resend invite', 'vakanssi' ) )
						: null,
					( settings.canSchedule && 'scheduled' === iv.status )
						? el( Button, { variant: 'link', isSmall: true, isBusy: busy, disabled: busy, onClick: function () { props.onComplete( iv.id, iv.status ); } }, __( 'Mark completed', 'vakanssi' ) )
						: null,
					( settings.canSchedule && 'canceled' !== iv.status && 'completed' !== iv.status )
						? el( Button, { isDestructive: true, variant: 'link', isSmall: true, isBusy: busy, disabled: busy, className: 'vakanssi-iv-cancel', onClick: function () { props.onCancel( iv.id, iv.status ); } }, __( 'Cancel interview', 'vakanssi' ) )
						: null
				)
			);
		} ) );
	}

	/**
	 * The Interviews panel (list + fixed-time schedule form).
	 */
	function InterviewsPanel( props ) {
		var data = props.data;
		var appId = data.application.id;

		var listState = useState( ( data && data.interviews ) || NO_INTERVIEWS );
		var items = listState[ 0 ];
		var setItems = listState[ 1 ];

		// The seed above runs once. This panel's key is the constant
		// 'interviews', so the drawer reuses the same instance across a same-id
		// refresh (a reload() from another panel) and the list would otherwise stay frozen on the payload the
		// drawer opened with. Keyed on the interviews array itself so the
		// drawer's unrelated optimistic patches, which keep that reference,
		// cannot discard a list this panel just refreshed itself.
		useEffect( function () {
			setItems( ( data && data.interviews ) || NO_INTERVIEWS );
			// eslint-disable-next-line react-hooks/exhaustive-deps -- the list itself is the identity that matters; `data` changes for unrelated reasons (see above).
		}, [ data && data.interviews ] );

		var typeState = useState( ( settings.types && settings.types[ 0 ] ) || '' );
		var whenState = useState( '' );
		var durState = useState( ( settings.defaults && settings.defaults.duration ) || 45 );
		var modeState = useState( ( settings.defaults && settings.defaults.mode ) || 'video' );
		var locState = useState( '' );
		// Internal notes. The column, the staff-only calendar document that
		// carries them, and the GDPR export field that discloses them all
		// existed already; nothing in the product could enter them, so the
		// value was always empty and the audience split in send_invites() never
		// actually diverged.
		var notesState = useState( '' );
		var peopleState = useState( {} );
		// Interviewers stored on the interview being edited who are NOT in the
		// picker: the picker caps at 100 users, and an operator must be able to
		// see and un-check everyone actually on the invite.
		var extraPeopleState = useState( NO_EXTRA_PEOPLE );
		var savingState = useState( false );
		var noticeState = useState( '' );
		// Progressive disclosure: the scheduling form starts collapsed behind a
		// toggle so the panel leads with the interview list.
		var showFormState = useState( false );
		// >0 while editing that interview's details in place (vs. 0 = creating a new one).
		var editingState = useState( 0 );
		// The status of the interview currently being edited (mirrors
		// editingState's id) — the compare-and-swap precondition submit()'s
		// update path sends as expected_status. A plain ref: it never drives a
		// render, just a POST body, and only matters while editingState is
		// truthy (submit()'s update branch), so it never needs resetting when
		// the form closes/reopens for a new create.
		var editingStatusRef = useRef( 0 );
		var confirmState = useState( null ); // Pending Modal confirm, or null.

		// Interview ids with a lifecycle write (cancel/complete/reschedule/
		// update) still in flight — `{ [id]: true }`. While an id is here its
		// row actions render disabled and re-invocations for it no-op, so a
		// double-click (or a slow-network "did that work?" re-click) can't
		// fire a second POST whose expected_status the first one already made
		// stale — that second write would 409 and attribute the "conflict" to
		// the user's OWN first click. The state drives the disabled rendering;
		// the ref is its synchronous mirror for the handler gates, because two
		// clicks landing in one event tick both run handlers captured off the
		// same render (whose state snapshot still says "not busy") — the same
		// stale-closure problem pipeline.js's drawerIdRef solves.
		var busyIvsState = useState( {} );
		var busyIvsRef = useRef( {} );

		// The job's "Interview" stage, lazily fetched once and cached here so
		// re-renders (e.g. after scheduling) don't refetch. `null` = not fetched
		// yet, `false` = fetched but no such stage exists for this job.
		var interviewStageState = useState( null );
		// The Interview stage, while "Email the candidate?" is open for a move
		// into it; null otherwise.
		var stageEmailState = useState( null );

		function set( s ) { return s[ 1 ]; }
		function val( s ) { return s[ 0 ]; }

		/**
		 * The scheduling form's fields as one comparable value.
		 *
		 * The time is left out while editing: the edit form neither shows nor
		 * sends it (rescheduling is its own control), so a value lingering in
		 * that state is not something the operator could lose.
		 *
		 * @param {Object}  f       Field values.
		 * @param {boolean} editing Whether the form is editing an existing interview.
		 * @return {string} Snapshot.
		 */
		function formSnapshot( f, editing ) {
			return JSON.stringify( [
				f.type,
				editing ? '' : f.when,
				String( f.dur ),
				f.mode,
				f.loc,
				f.notes,
				Object.keys( f.people ).filter( function ( k ) { return f.people[ k ]; } ).sort(),
			] );
		}

		// What a fresh "Schedule interview" form holds. resetForm() and the
		// initial state both start here.
		function defaultFields() {
			return {
				type: ( settings.types && settings.types[ 0 ] ) || '',
				when: '',
				dur: ( settings.defaults && settings.defaults.duration ) || 45,
				mode: ( settings.defaults && settings.defaults.mode ) || 'video',
				loc: '',
				notes: '',
				people: {},
			};
		}

		// The form as it was opened (defaults for a new interview, the stored
		// values for an edit), so "unsaved" means a field the operator actually
		// changed, never merely an open form.
		var baselineRef = useRef( null );
		if ( null === baselineRef.current ) {
			baselineRef.current = formSnapshot( defaultFields(), false );
		}

		function refreshTo( res ) {
			setItems( ( res && res.interviews ) || [] );
		}

		/**
		 * Whether a lifecycle write for this interview is still in flight —
		 * read from the ref (never the render's state snapshot) so the second
		 * click of a double-click is correctly seen as busy.
		 *
		 * @param {number} id Interview id.
		 * @return {boolean} True while a request for this id is outstanding.
		 */
		function isIvBusy( id ) {
			return !! busyIvsRef.current[ id ];
		}

		/**
		 * Mark (or clear) an interview's in-flight lifecycle write: updates
		 * the ref synchronously for the gates and mirrors it into state for
		 * the disabled rendering. Copy-on-write, so overlapping requests for
		 * two DIFFERENT ids can't clobber each other's flags.
		 *
		 * @param {number}  id   Interview id.
		 * @param {boolean} busy True to mark in flight, false to clear.
		 * @return {void}
		 */
		function markIvBusy( id, busy ) {
			var next = Object.assign( {}, busyIvsRef.current );
			if ( busy ) { next[ id ] = true; } else { delete next[ id ]; }
			busyIvsRef.current = next;
			set( busyIvsState )( next );
		}

		/**
		 * Shared 409 `vakanssi_conflict` / sessionExpired handler for the
		 * interview lifecycle writes that send `expected_status`
		 * (cancel/complete/reschedule, and the update path in submit()) —
		 * mirrors pipeline.js's handleMoveConflict: a stale precondition means
		 * a teammate already changed this interview, so this discards the
		 * local guess and shows the server's fresh list
		 * (`err.conflict.current.interviews`, the same shape refreshTo()
		 * already consumes) instead of silently retrying against stale data.
		 * submit()'s CREATE branch shares this same catch too — a concurrent
		 * create's own conflict already carries the identical
		 * `current.interviews` shape, so it benefits from the same refresh
		 * even though create never sends expected_status itself.
		 *
		 * @param {Object} err         Decorated rejection from vakanssi.api.
		 * @param {string} fallbackMsg Generic-failure notice when err is neither a conflict nor a session expiry.
		 * @return {void}
		 */
		function handleIvError( err, fallbackMsg ) {
			if ( err && err.conflict ) {
				if ( err.conflict.current && err.conflict.current.interviews ) {
					refreshTo( err.conflict.current );
				}
				set( noticeState )( ivConflictNotice( err ) );
				return;
			}

			if ( err && err.sessionExpired ) {
				sessionExpiredToast();
				return;
			}

			set( noticeState )( ( err && err.message ) || fallbackMsg );
		}

		function onCancel( id, status ) {
			if ( isIvBusy( id ) ) {
				return;
			}
			requestConfirm( set( confirmState ), {
				message: __( 'Cancel this interview? The candidate will be emailed that it was cancelled.', 'vakanssi' ),
				confirmLabel: __( 'Cancel interview', 'vakanssi' ),
				cancelLabel: __( 'Keep it', 'vakanssi' ),
				isDestructive: true,
				onConfirm: function () {
					// Re-checked at Confirm time (not just when the dialog
					// opened): the dialog can sit open while another request
					// runs, and a double-click on Confirm itself lands here
					// twice before any re-render.
					if ( isIvBusy( id ) ) {
						return;
					}
					markIvBusy( id, true );
					api( 'interviews/' + id + '/cancel', { method: 'POST', data: { expected_status: status } } )
						.then( function ( res ) {
							refreshTo( res );
							if ( res && res.invites_failed > 0 ) {
								set( noticeState )( __( 'Interview cancelled, but some cancellation emails failed to send.', 'vakanssi' ) );
							}
						} )
						.catch( function ( e ) {
							handleIvError( e, __( 'Could not cancel the interview.', 'vakanssi' ) );
						} )
						.finally( function () {
							markIvBusy( id, false );
						} );
				},
			} );
		}

		// The one lifecycle action that had no busyIds gate, while its four
		// siblings all did. Resend sends no expected_status, so the second
		// click of a double-click did not 409 — it went straight through and
		// mailed the candidate and every interviewer a second identical
		// calendar invite, logged as two sends in the timeline.
		function onResend( id ) {
			if ( isIvBusy( id ) ) {
				return;
			}
			markIvBusy( id, true );
			api( 'interviews/' + id + '/resend', { method: 'POST' } )
				.then( function ( res ) {
					refreshTo( res );
					// Q2: the response reports per-recipient delivery counts —
					// a mail failure never fails the resend, but the notice
					// must say so instead of claiming the invite went out.
					set( noticeState )(
						res && res.invites_failed > 0
							? __( 'Some invites failed to send.', 'vakanssi' )
							: __( 'Invite resent to the attendees.', 'vakanssi' )
					);
				} )
				.catch( function ( e ) { set( noticeState )( ( e && e.message ) || __( 'Could not resend the invite.', 'vakanssi' ) ); } )
				.finally( function () { markIvBusy( id, false ); } );
		}

		function onComplete( id, status ) {
			if ( isIvBusy( id ) ) {
				return;
			}
			markIvBusy( id, true );
			api( 'interviews/' + id + '/complete', { method: 'POST', data: { expected_status: status } } )
				.then( function ( res ) { refreshTo( res ); set( noticeState )( __( 'Interview marked completed.', 'vakanssi' ) ); } )
				.catch( function ( e ) { handleIvError( e, __( 'Could not mark the interview completed.', 'vakanssi' ) ); } )
				.finally( function () { markIvBusy( id, false ); } );
		}

		function onReschedule( id, when, status ) {
			if ( isIvBusy( id ) ) {
				return;
			}
			markIvBusy( id, true );
			api( 'interviews/' + id + '/reschedule', { method: 'POST', data: { when_local: when, expected_status: status } } )
				.then( function ( res ) {
					refreshTo( res );
					set( noticeState )(
						res && res.invites_failed > 0
							? __( 'Interview rescheduled. Some updated invites failed to send.', 'vakanssi' )
							: __( 'Interview rescheduled. Updated invites sent.', 'vakanssi' )
					);
				} )
				.catch( function ( e ) {
					handleIvError( e, __( 'Could not reschedule the interview.', 'vakanssi' ) );
				} )
				.finally( function () {
					markIvBusy( id, false );
				} );
		}

		// Lazily resolve whether this job has an "Interview" stage that differs
		// from the application's current stage — fetched once per panel mount,
		// re-checked whenever the interview list changes (post-schedule/move).
		function loadInterviewStage() {
			if ( null !== val( interviewStageState ) ) {
				return;
			}
			var jobId = data.application.job_id;
			api( 'stages?job=' + jobId )
				.then( function ( stages ) {
					// The server flags the Interview stage (StageService::interview_stage).
					// Never match a slug string here: slugs are user-editable and used to
					// be minted from the TRANSLATED stage name, so 'interview' silently
					// matched nothing on non-English sites and on any pipeline where the
					// stage had been deleted and re-created.
					var found = ( stages || [] ).filter( function ( s ) { return !! s.is_interview; } )[ 0 ];
					set( interviewStageState )( found || false );
				} )
				.catch( function () {
					set( interviewStageState )( false );
				} );
		}

		if ( items.length ) {
			loadInterviewStage();
		}

		// The Interview stage is always open-typed (never won/lost), so the
		// board's won/lost prompt never applied here. An open stage can still
		// email the candidate on entry (a module that emails on stage entry, GET /stages
		// `emails_on_entry`), and then this button offers the same choice the
		// board does before anything is sent: automation sets the default, it
		// never removes the choice.
		function onMoveToInterviewStage() {
			var stage = val( interviewStageState );
			if ( ! stage ) {
				return;
			}
			if ( true === stage.emails_on_entry && Components.Modal ) {
				// A withdrawn application keeps that status through the move and
				// is never emailed on stage entry, so there is nothing to ask.
				// The move says notify:false itself, so a drawer whose status is
				// out of date (a teammate reopened them) sends nothing unasked,
				// the same rule as the board's move flow.
				if ( 'withdrawn' === data.application.status ) {
					moveToStage( stage, false );
					return;
				}
				set( stageEmailState )( stage );
				return;
			}
			moveToStage( stage );
		}

		/**
		 * @param {Object}  stage  The Interview stage.
		 * @param {boolean} notify The operator's email choice; omit for none
		 *                         asked (the server's automatic send decides).
		 */
		function moveToStage( stage, notify ) {
			var body = { stage_id: stage.id };
			if ( 'boolean' === typeof notify ) {
				body.notify = notify;
			}
			api( 'applications/' + appId + '/move', { method: 'POST', data: body } )
				.then( function () {
					set( noticeState )( __( 'Moved to the Interview stage.', 'vakanssi' ) );
					if ( props.reload ) {
						props.reload();
					}
				} )
				.catch( function ( e ) {
					set( noticeState )( ( e && e.message ) || __( 'Could not move the application.', 'vakanssi' ) );
				} );
		}

		function togglePerson( id ) {
			var next = Object.assign( {}, val( peopleState ) );
			if ( next[ id ] ) { delete next[ id ]; } else { next[ id ] = true; }
			set( peopleState )( next );
		}

		function onEdit( iv ) {
			// '' stays ''. A blank title is stored blank and named by the
			// server when it mails, in the site's language; seeding the word
			// here put it back in the editor's language on the next save.
			set( typeState )( iv.title || '' );
			set( durState )( iv.duration || 45 );
			set( modeState )( iv.mode || 'video' );
			set( locState )( iv.location || '' );
			set( notesState )( iv.notes || '' );

			// Seed from `interviewer_options`: the stored interviewers the
			// SERVER says are still on the hiring roster, sent with the row
			// (InterviewService::build_payload). Someone whose hiring role was
			// removed is already absent from it, so a save cannot resubmit an
			// id the roster guard would reject.
			//
			// This used to intersect the stored ids with `settings.interviewers`
			// instead. That list is InterviewerRoster::all(), capped at 100
			// users by display name, while the server's guard is uncapped: on a
			// site with more than 100 hiring-role users, interviewer 101 had no
			// checkbox, fell out of the form's state, and changing only the
			// location silently removed them from the interview and from the
			// invite. Re-deriving stored state from a filtered VIEW of it is the
			// #247 bug class, and the filter here was a display cap.
			var options = iv.interviewer_options;
			if ( ! Array.isArray( options ) ) {
				// A payload from before that key existed (a drawer left open
				// across an upgrade). Fall back to the old intersection: still
				// lossy past 100 users, but never wrong in the other direction.
				options = ( settings.interviewers || [] ).filter( function ( u ) {
					return -1 !== ( iv.interviewer_ids || [] ).indexOf( u.id );
				} );
			}

			var people = {};
			options.forEach( function ( u ) { people[ u.id ] = true; } );
			set( peopleState )( people );
			// Anyone stored on this interview but missing from the picker needs
			// a checkbox of their own, or the operator can see they are on the
			// invite (the row lists them) and still has no way to remove them.
			set( extraPeopleState )( options );

			baselineRef.current = formSnapshot( {
				type: iv.title || '',
				when: '',
				dur: iv.duration || 45,
				mode: iv.mode || 'video',
				loc: iv.location || '',
				notes: iv.notes || '',
				people: people,
			}, true );

			editingStatusRef.current = iv.status;
			set( editingState )( iv.id );
			set( showFormState )( true );
			set( noticeState )( '' );
		}

		/**
		 * Return the scheduling form to its "new interview" state.
		 *
		 * Every field the edit path writes has to be listed here. It used to
		 * reset only `when`, the people and the editing id, so closing an edit
		 * and opening "Schedule interview" produced a CREATE form pre-filled
		 * with the previous interview's title, duration, mode and location, and
		 * saving it put one interview's video link on another. Bug class 11:
		 * a component reused across records has to reset every piece of state,
		 * not the ones that happened to look stale.
		 */
		function resetForm() {
			var fresh = defaultFields();
			set( typeState )( fresh.type );
			set( durState )( fresh.dur );
			set( modeState )( fresh.mode );
			set( locState )( fresh.loc );
			set( notesState )( fresh.notes );
			set( whenState )( fresh.when );
			set( peopleState )( fresh.people );
			baselineRef.current = formSnapshot( fresh, false );
			set( extraPeopleState )( NO_EXTRA_PEOPLE );
			set( editingState )( 0 );
			set( noticeState )( '' );
		}

		function submit() {
			var interviewers = Object.keys( val( peopleState ) ).map( function ( x ) { return parseInt( x, 10 ); } );
			var editing = val( editingState );

			var body = {
				title: val( typeState ),
				mode: val( modeState ),
				location: val( locState ),
				duration: parseInt( val( durState ), 10 ) || 45,
				interviewers: interviewers,
				notes: val( notesState ),
			};
			var url;
			if ( editing ) {
				// Same in-flight gate as the row actions: a row write (e.g.
				// Cancel) still pending for this interview would make the
				// captured expected_status stale before this update lands.
				if ( isIvBusy( editing ) ) {
					return;
				}
				url = 'interviews/' + editing + '/update';
				body.expected_status = editingStatusRef.current;
			} else {
				var start = localValue( val( whenState ) );
				if ( ! start ) {
					set( noticeState )( __( 'Pick an interview date and time.', 'vakanssi' ) );
					return;
				}
				body.start_local = start;
				url = 'applications/' + appId + '/interviews';
			}

			set( savingState )( true );
			set( noticeState )( '' );
			if ( editing ) {
				markIvBusy( editing, true );
			}
			api( url, { method: 'POST', data: body } )
				.then( function ( res ) {
					set( savingState )( false );
					refreshTo( res );
					resetForm();
					set( showFormState )( false );
					// Q2: the response now reports per-recipient delivery counts —
					// mail failure never fails the save, but the notice should say
					// so rather than always claiming "Invites sent."
					var savedMsg = editing ? __( 'Interview updated.', 'vakanssi' ) : __( 'Interview saved.', 'vakanssi' );
					var inviteMsg = '';
					if ( res && res.invites_failed > 0 ) {
						inviteMsg = __( 'Some invites failed to send.', 'vakanssi' );
					} else if ( res && res.invites_sent > 0 ) {
						inviteMsg = __( 'Invites sent.', 'vakanssi' );
					}
					// No third branch on purpose. An edit can send nothing, and
					// "Invites sent." was previously appended unconditionally,
					// which would have claimed a send that never happened.
					set( noticeState )( inviteMsg ? savedMsg + ' ' + inviteMsg : savedMsg );
				} )
				.catch( function ( e ) {
					set( savingState )( false );
					handleIvError( e, __( 'Could not save the interview.', 'vakanssi' ) );
				} )
				.finally( function () {
					if ( editing ) {
						markIvBusy( editing, false );
					}
				} );
		}

		// Tell the drawer when the scheduling or edit form holds changes a close or
		// a step to the next candidate would throw away. Without this the drawer
		// could not see them and discarded a half-filled form with no prompt.
		// Same contract as every other drawer panel: reported on every render, cleared
		// on unmount. A save resets the form, which clears it; so does closing it.
		var formDirty = val( showFormState ) && formSnapshot( {
			type: val( typeState ),
			when: val( whenState ),
			dur: val( durState ),
			mode: val( modeState ),
			loc: val( locState ),
			notes: val( notesState ),
			people: val( peopleState ),
		}, !! val( editingState ) ) !== baselineRef.current;
		useEffect( function () {
			if ( props.setDirty ) { props.setDirty( 'interviews', formDirty ); }
		} );

		// Captured outside the effect: depending on `props` would re-run this on
		// every prop change, which for a mount/unmount cleanup is exactly wrong.
		var reportDirty = props.setDirty;
		useEffect( function () {
			return function () {
				if ( reportDirty ) { reportDirty( 'interviews', false ); }
			};
			// eslint-disable-next-line react-hooks/exhaustive-deps
		}, [] );

		var header = el( 'h3', { className: 'vakanssi-iv-h' }, __( 'Interviews', 'vakanssi' ) );
		var list = el( InterviewList, { items: items, busyIds: val( busyIvsState ), setDirty: props.setDirty, onCancel: onCancel, onReschedule: onReschedule, onResend: onResend, onComplete: onComplete, onEdit: onEdit } );

		var stageMoveButton = null;
		var interviewStage = val( interviewStageState );
		if ( settings.canMove && interviewStage && interviewStage.id !== data.application.stage_id ) {
			stageMoveButton = el( Button, { variant: 'secondary', isSmall: true, className: 'vakanssi-iv-move-stage', onClick: onMoveToInterviewStage }, __( 'Move to Interview stage', 'vakanssi' ) );
		}

		// Same copy and the same three answers as the board's move prompt
		// (pipeline.js useMoveFlow), so the two paths cannot drift apart.
		var stageEmailModal = null;
		var emailStage = val( stageEmailState );
		if ( emailStage && Components.Modal ) {
			var closeEmail = function () { set( stageEmailState )( null ); };
			stageEmailModal = el(
				Components.Modal,
				{ title: __( 'Email the candidate?', 'vakanssi' ), onRequestClose: closeEmail },
				el( 'p', null, wp.i18n.sprintf(
					/* translators: 1: candidate name, 2: stage name. */
					__( 'Moving %1$s to “%2$s” sends them the automated email for that stage, unless they have already had it.', 'vakanssi' ),
					data.application.candidate_name || __( 'this candidate', 'vakanssi' ),
					emailStage.name
				) ),
				el( 'div', { className: 'vakanssi-drawer-actions' },
					el( Button, { variant: 'primary', onClick: function () { closeEmail(); moveToStage( emailStage, true ); } }, __( 'Send email & move', 'vakanssi' ) ),
					el( Button, { variant: 'secondary', style: { marginInlineStart: '8px' }, onClick: function () { closeEmail(); moveToStage( emailStage, false ); } }, __( 'Move without emailing', 'vakanssi' ) ),
					el( Button, { variant: 'tertiary', style: { marginInlineStart: '8px' }, onClick: closeEmail }, __( 'Cancel', 'vakanssi' ) )
				)
			);
		}

		if ( ! settings.canSchedule ) {
			return el( 'div', { className: 'vakanssi-iv' }, header, list, stageMoveButton, stageEmailModal );
		}

		// The value being edited gets an option of its own when the list does
		// not have it (a blank title, or a type since removed from Settings),
		// so the select shows what a save will send instead of the first type.
		var typeList = ( settings.types || [] ).slice();
		if ( -1 === typeList.indexOf( val( typeState ) ) ) {
			typeList.unshift( val( typeState ) );
		}
		var typeOptions = typeList.map( function ( t ) {
			return el( 'option', { key: t, value: t }, t || __( 'Interview', 'vakanssi' ) );
		} );

		var modeOptions = ( settings.modes && settings.modes.length ? settings.modes : [ 'video', 'phone', 'onsite' ] ).map( function ( m ) {
			return el( 'option', { key: m, value: m }, modeLabel( m ) );
		} );

		// The picker, plus anyone this interview already has who is not in it.
		// InterviewerRoster::all() caps at 100 users by display name, so on a
		// large site the picker is a WINDOW onto the roster, not the roster. A
		// stored interviewer outside that window still has to render a box, or
		// the operator sees them named on the row and has no control for them.
		var seenPeople = {};
		var peopleOptions = [];
		( settings.interviewers || [] ).concat( val( extraPeopleState ) ).forEach( function ( u ) {
			if ( ! u || seenPeople[ u.id ] ) {
				return;
			}
			seenPeople[ u.id ] = true;
			peopleOptions.push( u );
		} );

		var people = peopleOptions.map( function ( u ) {
			return el( 'label', { key: u.id, className: 'vakanssi-iv-person' },
				el( 'input', { type: 'checkbox', checked: !! val( peopleState )[ u.id ], onChange: function () { togglePerson( u.id ); } } ),
				' ' + u.name
			);
		} );

		var timeField = el( 'div', { className: 'vakanssi-iv-row' },
			el( 'label', { htmlFor: 'vakanssi-iv-when' }, __( 'Date & time', 'vakanssi' ) ),
			el( 'input', { id: 'vakanssi-iv-when', type: 'datetime-local', value: val( whenState ), onChange: function ( e ) { set( whenState )( e.target.value ); } } )
		);

		// Hint shown under the datetime field so recruiters know times are
		// read/saved in the site timezone (not their browser's).
		var tzHint = el( 'p', { className: 'description vakanssi-tz-hint' },
			wp.i18n.sprintf(
				/* translators: %s: timezone name, e.g. "Asia/Jerusalem". */
				__( 'Times are in the site timezone (%s).', 'vakanssi' ),
				settings.tz || 'UTC'
			)
		);

		var form = el( 'div', { className: 'vakanssi-iv-form' },
			el( 'div', { className: 'vakanssi-iv-row' },
				el( 'label', { htmlFor: 'vakanssi-iv-type' }, __( 'Type', 'vakanssi' ) ),
				el( 'select', { id: 'vakanssi-iv-type', value: val( typeState ), onChange: function ( e ) { set( typeState )( e.target.value ); } }, typeOptions )
			),
			el( 'div', { className: 'vakanssi-iv-row vakanssi-iv-2col' },
				el( 'span', null,
					el( 'label', { htmlFor: 'vakanssi-iv-dur' }, __( 'Minutes', 'vakanssi' ) ),
					el( 'input', { id: 'vakanssi-iv-dur', type: 'number', min: 5, max: 480, value: val( durState ), onChange: function ( e ) { set( durState )( e.target.value ); } } )
				),
				el( 'span', null,
					el( 'label', { htmlFor: 'vakanssi-iv-mode' }, __( 'Mode', 'vakanssi' ) ),
					el( 'select', { id: 'vakanssi-iv-mode', value: val( modeState ), onChange: function ( e ) { set( modeState )( e.target.value ); } }, modeOptions )
				)
			),
			el( 'div', { className: 'vakanssi-iv-row' },
				el( 'label', { htmlFor: 'vakanssi-iv-loc' }, __( 'Location / link', 'vakanssi' ) ),
				el( 'input', { id: 'vakanssi-iv-loc', type: 'text', value: val( locState ), placeholder: __( 'https://meet… or an address', 'vakanssi' ), onChange: function ( e ) { set( locState )( e.target.value ); } } )
			),
			people.length ? el( 'div', { className: 'vakanssi-iv-row' }, el( 'label', null, __( 'Interviewers', 'vakanssi' ) ), el( 'div', { className: 'vakanssi-iv-people' }, people ) ) : null,
			el( 'div', { className: 'vakanssi-iv-row' },
				el( 'label', { htmlFor: 'vakanssi-iv-notes' }, __( 'Internal notes', 'vakanssi' ) ),
				el( 'textarea', {
					id: 'vakanssi-iv-notes',
					rows: 3,
					value: val( notesState ),
					'aria-describedby': 'vakanssi-iv-notes-help',
					placeholder: __( 'Agenda, what to probe, anything the panel should know', 'vakanssi' ),
					onChange: function ( e ) { set( notesState )( e.target.value ); },
				} ),
				el( 'p', { className: 'description', id: 'vakanssi-iv-notes-help' }, __( 'Added to the calendar invite your interviewers receive, never the candidate\'s. A data request from the candidate would still include it.', 'vakanssi' ) )
			),
			val( editingState ) ? null : timeField,
			val( editingState ) ? null : tzHint,
			el( 'div', { className: 'vakanssi-iv-actions' },
				el( Button, { variant: 'primary', isBusy: val( savingState ), disabled: val( savingState ), onClick: submit }, val( editingState ) ? __( 'Save changes', 'vakanssi' ) : __( 'Schedule interview', 'vakanssi' ) )
			)
		);

		// The notice lives at the panel level (not inside the form) so success
		// and error feedback stays visible while the form is collapsed.
		// role="status" so a conflict's "the list has been refreshed" text (or
		// any other notice here) is announced to assistive tech the same way
		// every other conflict surface in the admin islands is.
		var notice = val( noticeState )
			? el( 'p', { className: 'vakanssi-iv-notice', role: 'status' }, val( noticeState ) )
			: null;

		var toggle = el( Button, {
			variant: 'secondary',
			isSmall: true,
			className: 'vakanssi-iv-toggle',
			'aria-expanded': val( showFormState ),
			// Closing the form ends whatever it was editing, so everything it
			// holds goes with it. Clearing only the editing id left the next
			// "Schedule interview" showing the last edited interview's title,
			// duration, mode and location, and saving that created a NEW
			// interview carrying another one's video link.
			onClick: function () { var next = ! val( showFormState ); set( showFormState )( next ); if ( ! next ) { resetForm(); } },
		}, val( showFormState ) ? __( 'Hide scheduling form', 'vakanssi' ) : __( 'Schedule interview', 'vakanssi' ) );

		return el( 'div', { className: 'vakanssi-iv' }, header, list, stageMoveButton, stageEmailModal, toggle, notice, val( showFormState ) ? form : null, confirmDialog( val( confirmState ), function () { set( confirmState )( null ); } ) );
	}

	wp.hooks.addFilter(
		'vakanssi.pipeline.drawer_panels',
		'vakanssi/interviews',
		function ( panels, data, helpers ) {
			if ( ! data || ! data.application ) {
				return panels;
			}
			return panels.concat( [ {
				id: 'interviews',
				title: __( 'Interviews', 'vakanssi' ),
				node: el( InterviewsPanel, {
					key: 'interviews',
					data: data,
					reload: helpers && helpers.reload,
					// Lets the drawer warn before it discards a half-filled form.
					setDirty: helpers && helpers.setDirty,
				} ),
			} ] );
		}
	);
}( window.wp, window.vakanssiInterviews ) );
