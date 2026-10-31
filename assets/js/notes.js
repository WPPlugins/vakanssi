/**
 * Vakanssi — Notes drawer panel (build-free React island).
 *
 * Registers a `vakanssi.pipeline.drawer_panels` filter to add a "Notes" panel to
 * the pipeline candidate drawer: read the internal note thread, and post, edit
 * and delete notes.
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
	var __ = wp.i18n.__;
	var Components = wp.components || {};
	var Button = Components.Button || 'button';

	// Shared admin modules (`vakanssi-api` / `vakanssi-ui` dependencies).
	// The api client prefixes `vakanssi/v1/` itself, which also retires this
	// island's historical divergence of localizing rest_url('vakanssi/v1').
	var api = shared.api.request;
	var confirmDialog = shared.ui.confirmDialog;
	var requestConfirm = shared.ui.requestConfirm;

	function val( s ) { return s[ 0 ]; }
	function set( s ) { return s[ 1 ]; }

	/**
	 * The reason the server gave for refusing a write, or the fallback.
	 *
	 * Only a `vakanssi_*` REST error carries a message this plugin wrote for
	 * the author ("The note is empty."). apiFetch rejects a non-JSON reply or
	 * a network failure with a message of its own (`invalid_json`,
	 * `fetch_error`), which names nothing the author can act on, so those keep
	 * the fallback.
	 *
	 * @param {*}      err      Rejection from the api client.
	 * @param {string} fallback Message when the server gave no reason.
	 * @return {string} Message to show.
	 */
	function serverMessage( err, fallback ) {
		if ( err && 'string' === typeof err.code && 0 === err.code.indexOf( 'vakanssi_' ) && 'string' === typeof err.message && '' !== err.message ) {
			return err.message;
		}
		return fallback;
	}

	// One shared stand-in for "this payload carries no notes block", so
	// the resync effect below has a stable identity to compare and does not
	// re-render the panel on every pass through it.
	var NO_COLLABORATION = { notes: [] };

	/**
	 * A plain note textarea.
	 *
	 * @param {Object}   props               Field props.
	 * @param {string}   props.value         Textarea text.
	 * @param {Function} props.onChange      Called with the new text.
	 * @param {string}   props.ariaLabel     Textarea label.
	 * @param {string}   [props.placeholder] Textarea placeholder.
	 * @param {string}   props.className     Textarea class attribute.
	 * @param {boolean}  [props.disabled]    Whether the textarea is disabled.
	 * @return {Object} The textarea element.
	 */
	function PlainNoteField( props ) {
		return el( 'textarea', {
			className: props.className,
			rows: 3,
			disabled: props.disabled,
			'aria-label': props.ariaLabel,
			value: props.value,
			placeholder: props.placeholder,
			onChange: function ( e ) { props.onChange( e.target.value ); },
		} );
	}

	// The field the thread's edit form and the composer render.
	var NoteField = PlainNoteField;

	/**
	 * The notes panel: read-only thread + a composer.
	 */
	function NotesPanel( props ) {
		var data = props.data;
		var appId = data.application.id;
		var initial = data.collaboration || NO_COLLABORATION;

		var stateState = useState( initial );
		var state = val( stateState );
		var setState = set( stateState );

		// useState's argument is a SEED, read once. This panel is keyed 'notes'
		// (a constant), so the drawer keeps the same instance across a same-id
		// refresh — a banner's "Refresh" action, and the reload() this panel
		// itself fires after a post or delete — and the thread would otherwise go
		// on rendering the payload the drawer was opened with. A swap to another
		// application only looked safe because that path nulls `data` and
		// unmounts the whole subtree; load() never does, so the id in the key is
		// not what makes this correct.
		//
		// Keyed on the notes block, not on `data`: the drawer rebuilds
		// `data` for unrelated optimistic patches (a rating click) while keeping
		// this reference, and reseeding there would throw away a note this
		// operator had just posted.
		useEffect( function () {
			setState( data.collaboration || NO_COLLABORATION );
			// eslint-disable-next-line react-hooks/exhaustive-deps -- the block itself is the identity that matters; `data` changes for unrelated reasons (see above).
		}, [ data.collaboration ] );

		var bodyState = useState( '' );
		var busyState = useState( false );
		var noticeState = useState( null ); // null, or { text, target } where target is 'composer' or a note id.
		var editState = useState( null ); // null, or the open edit: { id, body, original, ... }.
		var confirmState = useState( null ); // Pending Modal confirm, or null.

		// wp_localize_script serialises these as strings ("1"/"0"), so coerce
		// before comparing — and never trust "0" as truthy.
		var currentUserId = parseInt( settings.currentUser, 10 ) || 0;
		var canModerate = '1' === String( settings.canModerate );
		var canCollaborate = '1' === String( settings.canCollaborate );

		// `original` is the body as loaded; `body` tracks the textarea as typed.
		// Sending `original` as expected_body lets the server reject a save built
		// on a stale copy (the same note edited in another tab) instead of
		// silently overwriting the newer text.
		function startEdit( n ) {
			var next = {
				id: n.id,
				body: n.body,
				original: n.body,
			};
			set( editState )( next );
		}
		// Notices are keyed to the form that raised them. The composer and an open
		// edit form fail independently, so a message parked next to the wrong Save
		// button reads as that form's failure while the one that actually failed
		// looks like it succeeded.
		function notify( text, target ) { set( noticeState )( { text: text, target: target } ); }

		// Only ever clear our own: the other form's failure is still true.
		function clearNotice( target ) {
			set( noticeState )( function ( cur ) { return ( cur && cur.target === target ) ? null : cur; } );
		}

		function cancelEdit() {
			var e = val( editState );
			set( editState )( null );
			// Dismissing the form dismisses its error.
			if ( e ) { clearNotice( e.id ); }
		}

		// Updater form, not `val( editState )`: a stale read would let a second
		// write in the same batch throw away the first.
		function setEditBody( text ) {
			set( editState )( function ( cur ) { return Object.assign( {}, cur, { body: text } ); } );
		}

		function saveEdit() {
			var e = val( editState );
			if ( ! e ) { return; }
			var body = ( e.body || '' ).trim();
			if ( ! body ) { return; }
			var payload = { body: body, expected_body: e.original };
			set( busyState )( true );
			clearNotice( e.id );
			api( 'applications/' + appId + '/notes/' + e.id, { method: 'PUT', data: payload } )
				.then( function ( res ) { set( busyState )( false ); setState( res ); set( editState )( null ); } )
				.catch( function ( err ) {
					set( busyState )( false );
					if ( err && err.conflict && err.conflict.current ) {
						setState( err.conflict.current );
						set( editState )( null );
						// Still keyed to the note even though the editor just closed:
						// the render falls back to the composer (or a standalone line)
						// so the message is never swallowed.
						notify( __( 'This note was changed somewhere else. Showing the latest version.', 'vakanssi' ), e.id );
						return;
					}
					notify( serverMessage( err, __( 'Could not save the note.', 'vakanssi' ) ), e.id );
				} );
		}

		function deleteNote( n ) {
			requestConfirm( set( confirmState ), {
				message: __( 'Delete this note? This cannot be undone.', 'vakanssi' ),
				confirmLabel: __( 'Delete', 'vakanssi' ),
				isDestructive: true,
				onConfirm: function () {
					set( busyState )( true );
					clearNotice( 'composer' );
					api( 'applications/' + appId + '/notes/' + n.id, { method: 'DELETE' } )
						.then( function ( res ) {
							set( busyState )( false );
							setState( res );
							if ( props.reload ) { props.reload(); }
						} )
						.catch( function () { set( busyState )( false ); notify( __( 'Could not delete the note.', 'vakanssi' ), 'composer' ); } );
				},
			} );
		}

		function canEditNote( n ) { return currentUserId > 0 && n.user_id === currentUserId; }
		function canDeleteNote( n ) { return canEditNote( n ) || canModerate; }

		function postNote() {
			var body = val( bodyState ).trim();
			if ( ! body ) {
				notify( __( 'Write a note first.', 'vakanssi' ), 'composer' );
				return;
			}
			var postData = { body: body };
			set( busyState )( true );
			clearNotice( 'composer' );
			api( 'applications/' + appId + '/notes', { method: 'POST', data: postData } )
				.then( function ( res ) {
					set( busyState )( false );
					setState( res );
					set( bodyState )( '' );
					// The thread above is already correct from `res`; this refreshes
					// the payload the tab badge is built from. `load()` does not blank
					// the drawer body, so the open tab is not disturbed.
					if ( props.reload ) { props.reload(); }
				} )
				.catch( function ( err ) { set( busyState )( false ); notify( serverMessage( err, __( 'Could not post the note.', 'vakanssi' ) ), 'composer' ); } );
		}

		// Tell the drawer when this panel holds something a close or a step to
		// the next candidate would throw away: a half-typed note in the composer,
		// or an open edit whose text differs from the note as loaded. An edit
		// form merely open, unchanged, is not unsaved work.
		//
		// The drawer cannot see this state, so without the report it closed and
		// stepped on with no prompt and the text was gone. Same contract as every
		// other drawer panel: reported on every render, cleared on unmount so a
		// panel that has gone away never keeps the guard armed.
		//
		// An edit counts only while its note is still in the thread. A note a
		// moderator deleted elsewhere drops out on the next refresh and takes its
		// edit form off screen; still counting it would prompt on every close
		// with nothing left to keep editing.
		var openEdit = val( editState );
		if ( openEdit && ! ( state.notes || [] ).some( function ( n ) { return n.id === openEdit.id; } ) ) {
			openEdit = null;
		}
		var unsaved = '' !== val( bodyState ).trim() || ( !! openEdit && openEdit.body !== openEdit.original );
		useEffect( function () {
			if ( props.setDirty ) { props.setDirty( 'notes', unsaved ); }
		} );

		// Captured outside the effect: depending on `props` would re-run this on
		// every prop change, which for a mount/unmount cleanup is exactly wrong.
		var reportDirty = props.setDirty;
		useEffect( function () {
			return function () {
				if ( reportDirty ) { reportDirty( 'notes', false ); }
			};
			// eslint-disable-next-line react-hooks/exhaustive-deps
		}, [] );

		var header = el( 'h3', { className: 'vakanssi-notes-h' }, __( 'Notes', 'vakanssi' ) );

		// Exactly one notice on screen, next to the form that raised it. An edit
		// form can only claim it while that note is still open, so a 409 (which
		// closes the editor) falls back to the composer, and to a standalone line
		// when there is no composer to fall back to.
		var notice = val( noticeState );
		var editingId = val( editState ) ? val( editState ).id : null;
		var noticeForEdit = !! notice && null !== editingId && notice.target === editingId;
		var noticeForComposer = !! notice && ! noticeForEdit && canCollaborate;
		var noticeOrphan = !! notice && ! noticeForEdit && ! canCollaborate;
		function noticeEl( tag ) { return el( tag, { className: 'vakanssi-notes-notice' }, notice.text ); }

		var thread = ( state.notes && state.notes.length )
			? el( 'ul', { className: 'vakanssi-notes-thread' }, state.notes.map( function ( n ) {
				var editing = val( editState ) && val( editState ).id === n.id;
				var editFieldProps = editing ? {
					value: val( editState ).body,
					onChange: setEditBody,
					ariaLabel: __( 'Edit note', 'vakanssi' ),
					className: 'vakanssi-notes-body vakanssi-notes-edit-body',
					disabled: val( busyState ),
				} : null;
				return el( 'li', { key: n.id, className: 'vakanssi-notes-note' },
					el( 'div', { className: 'vakanssi-notes-note-head' },
						el( 'strong', null, n.author ), n.when_display ? el( 'span', { className: 'vakanssi-notes-when' }, ' · ' + n.when_display ) : null,
						( ! editing && ( canEditNote( n ) || canDeleteNote( n ) ) )
							? el( 'span', { className: 'vakanssi-notes-note-actions' },
								canEditNote( n ) ? el( Button, { variant: 'link', isSmall: true, onClick: function () { startEdit( n ); } }, __( 'Edit', 'vakanssi' ) ) : null,
								canDeleteNote( n ) ? el( Button, { variant: 'link', isSmall: true, isDestructive: true, onClick: function () { deleteNote( n ); } }, __( 'Delete', 'vakanssi' ) ) : null
							)
							: null
					),
					editing
						? el( 'div', { className: 'vakanssi-notes-edit' },
							el( NoteField, editFieldProps ),
							el( 'div', { className: 'vakanssi-notes-actions vakanssi-notes-edit-actions' },
								el( Button, { variant: 'primary', isSmall: true, isBusy: val( busyState ), disabled: val( busyState ), onClick: saveEdit }, __( 'Save', 'vakanssi' ) ),
								el( Button, { variant: 'tertiary', isSmall: true, onClick: cancelEdit }, __( 'Cancel', 'vakanssi' ) ),
								// A failed save says so where the author is looking.
								noticeForEdit ? noticeEl( 'span' ) : null
							)
						)
						: el( 'div', { className: 'vakanssi-notes-note-body' },
							n.body ),
					null
				);
			} ) )
			: el( 'p', { className: 'vakanssi-notes-empty' }, __( 'No notes yet.', 'vakanssi' ) );

		var composerFieldProps = {
			value: val( bodyState ),
			onChange: set( bodyState ),
			ariaLabel: __( 'Add an internal note', 'vakanssi' ),
			placeholder: __( 'Add an internal note…', 'vakanssi' ),
			className: 'vakanssi-notes-body vakanssi-notes-composer-body',
			disabled: val( busyState ),
		};
		var composer = canCollaborate ? el( 'div', { className: 'vakanssi-notes-form' },
			el( NoteField, composerFieldProps ),
			el( 'div', { className: 'vakanssi-notes-actions vakanssi-notes-composer-actions' },
				el( Button, { variant: 'primary', isBusy: val( busyState ), disabled: val( busyState ), onClick: postNote }, __( 'Post note', 'vakanssi' ) ),
				noticeForComposer ? noticeEl( 'span' ) : null
			)
		) : null;

		return el( 'div', { className: 'vakanssi-notes' }, header, thread, noticeOrphan ? noticeEl( 'p' ) : null, composer, confirmDialog( val( confirmState ), function () { set( confirmState )( null ); } ) );
	}

	wp.hooks.addFilter(
		'vakanssi.pipeline.drawer_panels',
		'vakanssi/notes',
		function ( panels, data, helpers ) {
			if ( ! data || ! data.application ) {
				return panels;
			}
			var collab = data.collaboration || {};
			return panels.concat( [ {
				id: 'notes',
				title: __( 'Notes', 'vakanssi' ),
				// How many notes are in here, the same thing the Activity badge
				// means. Read from the drawer payload, not the panel's own state,
				// because the descriptor is built outside the component -- which is
				// why posting and deleting call `reload()`: without it the badge
				// would freeze at whatever the count was when the drawer opened,
				// and a number that looks exact but is not is worse than none.
				count: ( collab.notes && collab.notes.length ) || null,
				node: el( NotesPanel, {
					key: 'notes',
					data: data,
					reload: helpers && helpers.reload,
					// Lets the drawer warn before it discards a half-typed note.
					setDirty: helpers && helpers.setDirty,
				} ),
			} ] );
		}
	);
}( window.wp, window.vakanssiNotes ) );
