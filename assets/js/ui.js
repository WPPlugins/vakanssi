/**
 * Vakanssi — shared UI primitives (`window.vakanssi.ui`).
 *
 * Build-free companion to `vakanssi.api` (assets/js/api.js): a managed toast
 * region, an inline conflict/notice Banner, and the branded confirm-dialog
 * helpers several islands used to copy-paste (confirmDialog()/
 * requestConfirm(), extracted verbatim from pipeline.js). Uses WordPress's
 * bundled packages (wp.element / wp.components / wp.i18n / wp.a11y) so it
 * ships from source with no webpack build.
 *
 * @package Vakanssi
 */
( function ( wp ) {
	'use strict';

	window.vakanssi = window.vakanssi || {};

	if ( ! wp || ! wp.element || ! wp.components || ! wp.i18n ) {
		return;
	}

	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var useEffect = wp.element.useEffect;
	var useRef = wp.element.useRef;
	var __ = wp.i18n.__;
	var sprintf = wp.i18n.sprintf;
	var Components = wp.components;
	var Snackbar = Components.Snackbar;
	var Button = Components.Button || 'button';
	var Modal = Components.Modal;

	/* ----------------------------------------------------------------------
	 * Branded confirm dialog (extracted verbatim from the pipeline.js /
	 * notes.js / interviews.js triplicate — every island now calls these
	 * instead of keeping its own copy). `pending` is
	 * { message, confirmLabel?, cancelLabel?, isDestructive?, title?, onConfirm }.
	 * -------------------------------------------------------------------- */

	function confirmDialog( pending, onClose ) {
		if ( ! Modal || ! pending ) { return null; }
		return el( Modal, { title: pending.title || __( 'Please confirm', 'vakanssi' ), onRequestClose: onClose, className: 'vakanssi-confirm-modal' },
			el( 'p', { className: 'vakanssi-confirm-msg' }, pending.message ),
			el( 'div', { className: 'vakanssi-confirm-actions' },
				el( Button, { variant: 'tertiary', onClick: onClose }, pending.cancelLabel || __( 'Cancel', 'vakanssi' ) ),
				el( Button, { variant: 'primary', isDestructive: !! pending.isDestructive, onClick: function () { var cb = pending.onConfirm; onClose(); if ( cb ) { cb(); } } }, pending.confirmLabel || __( 'Confirm', 'vakanssi' ) )
			)
		);
	}

	// Ask for confirmation via the Modal, or fall back to native confirm when
	// wp.components.Modal is unavailable (so the action never becomes unreachable).
	function requestConfirm( setPending, opts ) {
		if ( ! Modal ) {
			// eslint-disable-next-line no-alert
			if ( window.confirm( opts.message ) && opts.onConfirm ) { opts.onConfirm(); }
			return;
		}
		setPending( opts );
	}

	/* ----------------------------------------------------------------------
	 * Banner — an inline warning/error/info notice (e.g. a stale-conflict
	 * callout in a drawer). NOT a toast: it stays mounted for as long as the
	 * caller keeps rendering it. `role` drives assistive-tech behaviour
	 * ("alert" = assertive live region, "status" = polite). `children` is
	 * also spoken explicitly via wp.a11y.speak(), since some screen readers
	 * don't reliably announce a freshly-inserted role="alert" node the way
	 * they do a text mutation inside a live region already on the page — a
	 * plain string is spoken as-is; anything richer (e.g. a conflict message
	 * with a <bdi>-wrapped name) is removed to text first via
	 * wp.element.renderToString(), the same fallback wp.components' own
	 * Snackbar uses (useSpokenMessage), so speak() never gets nothing.
	 * -------------------------------------------------------------------- */

	function Banner( props ) {
		props = props || {};
		var tone = props.tone || 'info';
		var role = props.role || ( 'error' === tone ? 'alert' : 'status' );
		var actions = props.actions || [];
		var spoken = 'string' === typeof props.children ? props.children : wp.element.renderToString( props.children );
		var nodeRef = useRef( null );

		useEffect(
			function () {
				if ( wp.a11y && wp.a11y.speak && spoken ) {
					wp.a11y.speak( spoken, 'error' === tone ? 'assertive' : 'polite' );
				}
			},
			[ spoken, tone ]
		);

		// An alert is raised in response to something the operator just did, and
		// its buttons are the only way out of it. The button that triggers one
		// (Save, at the foot of a long form) is usually far down the page, so the
		// banner appears above the fold, out of sight: the operator sees nothing
		// happen and their save looks like it silently did nothing. Bring it to
		// them. Only for role="alert" — a polite status banner is ambient and
		// must not yank the page around.
		useEffect(
			function () {
				var node = nodeRef.current;
				if ( 'alert' !== role || ! node || 'function' !== typeof node.scrollIntoView ) {
					return;
				}

				var rect = node.getBoundingClientRect();
				var hidden = rect.top < 0 || rect.bottom > ( window.innerHeight || 0 );
				// Also treat "painted under sticky chrome" as hidden: on-screen by
				// coordinates, but the click lands on whatever covers it.
				if ( ! hidden && document.elementFromPoint ) {
					var probe = document.elementFromPoint( rect.left + Math.min( 24, rect.width / 2 ), rect.top + Math.min( 8, rect.height / 2 ) );
					hidden = !! probe && probe !== node && ! node.contains( probe );
				}

				if ( hidden ) {
					node.scrollIntoView( { block: 'center' } );
				}
			},
			[ spoken, role ]
		);

		return el( 'div', { className: 'vakanssi-banner vakanssi-banner--' + tone, role: role, ref: nodeRef },
			el( 'div', { className: 'vakanssi-banner__content' }, props.children ),
			actions.length ? el( 'div', { className: 'vakanssi-banner__actions' },
				actions.map( function ( action, i ) {
					return el( Button, { key: i, variant: action.variant || 'tertiary', isSmall: true, onClick: action.onClick }, action.label );
				} )
			) : null
		);
	}

	/* ----------------------------------------------------------------------
	 * Toast manager — a single lazily-mounted #vakanssi-toast-region hosts
	 * every toast any island raises, so two islands on the same screen never
	 * fight over their own competing notice areas. `vakanssi.ui.toast()` is a
	 * plain imperative call (not a hook): it can be invoked from anywhere — a
	 * fetch .catch(), a REST conflict handler, an interval — and returns
	 * { dismiss() } for the caller to close it early (e.g. once a retried
	 * request succeeds).
	 *
	 * State lives in this closure, not in React state: every mutation
	 * re-invokes `root.render()` with a fresh element tree, which is the
	 * standard, race-free way to drive a React root imperatively from
	 * outside React (no useState/useEffect subscription timing to get
	 * wrong).
	 * -------------------------------------------------------------------- */

	var TOAST_REGION_ID = 'vakanssi-toast-region';
	var toasts = [];
	var toastRoot = null;
	var toastSeq = 0;

	/**
	 * Default auto-dismiss duration (ms) for a tone; `false` means persistent.
	 *
	 * @param {string} tone Toast tone.
	 * @return {number|boolean} Milliseconds, or false for persistent.
	 */
	function toneDefaultMs( tone ) {
		if ( 'warning' === tone ) { return 8000; }
		if ( 'error' === tone ) { return false; }
		return 4000; // info, success, and any unrecognized tone.
	}

	/**
	 * Whether an autoDismiss value means "never auto-dismiss" — false, 0,
	 * omitted, or a non-finite number (e.g. Infinity) all count.
	 *
	 * @param {*} ms Candidate duration.
	 * @return {boolean} True when the toast should stay until dismissed.
	 */
	function isPersistent( ms ) {
		return ! ms || ! Number.isFinite( ms );
	}

	function findToast( id ) {
		for ( var i = 0; i < toasts.length; i++ ) {
			if ( toasts[ i ].id === id ) { return toasts[ i ]; }
		}
		return null;
	}

	/**
	 * Render the current toast list into the mounted region. A no-op until
	 * the first toast() call has created the region.
	 *
	 * @return {void}
	 */
	function renderRegion() {
		if ( ! toastRoot ) { return; }

		toastRoot.render(
			el( Fragment, null,
				toasts.map( function ( t ) {
					return el( Snackbar, {
						key: t.id,
						explicitDismiss: true,
						politeness: 'error' === t.tone ? 'assertive' : 'polite',
						actions: t.actions,
						className: 'vakanssi-toast vakanssi-toast--' + t.tone,
						onDismiss: function () { dismiss( t.id ); },
						onRemove: function () { dismiss( t.id ); },
					// One inline child, so the sentence flows as text beside
					// the actions in Snackbar's flex row (see sprintfBdi()),
					// whatever shape the message came in.
					}, Array.isArray( t.message ) ? el( 'span', { className: 'vakanssi-toast__text' }, t.message ) : t.message );
				} )
			)
		);
	}

	/**
	 * Lazily create #vakanssi-toast-region on document.body and mount the
	 * managed Snackbar list into it. Safe to call repeatedly — only the
	 * first call actually mounts.
	 *
	 * @return {void}
	 */
	function ensureRegion() {
		if ( toastRoot || ! wp.element.createRoot || ! document || ! document.body ) { return; }

		var host = document.getElementById( TOAST_REGION_ID );
		if ( ! host ) {
			host = document.createElement( 'div' );
			host.id = TOAST_REGION_ID;
			host.className = 'vakanssi-toast-region';
			host.setAttribute( 'role', 'region' );
			host.setAttribute( 'aria-label', __( 'Notifications', 'vakanssi' ) );
			document.body.appendChild( host );
		}

		toastRoot = wp.element.createRoot( host );
	}

	/**
	 * Remove a toast (clearing its pending auto-dismiss timer, if any) and
	 * re-render. Safe to call for an id that no longer exists.
	 *
	 * @param {string} id Toast id.
	 * @return {void}
	 */
	function dismiss( id ) {
		var existing = findToast( id );
		if ( existing && existing.timer ) {
			clearTimeout( existing.timer );
		}
		toasts = toasts.filter( function ( t ) { return t.id !== id; } );
		renderRegion();
	}

	/**
	 * Show a managed toast. Calling it again with the same `id` while that
	 * toast is still showing replaces it in place (fresh message/tone/
	 * actions, timer restarted) instead of stacking a second one — e.g. a
	 * retried request re-raising the same conflict.
	 *
	 * @param {Object}         opts               Toast options.
	 * @param {string}         [opts.id]          Dedupe key; auto-generated when omitted.
	 * @param {string}         opts.message       Toast text.
	 * @param {string}         [opts.tone]        info|success|warning|error. Default 'info'.
	 * @param {Object[]}       [opts.actions]     [{ label, onClick }].
	 * @param {number|boolean} [opts.autoDismiss] Explicit ms, or false for persistent.
	 *                                            Defaults by tone: info/success 4000, warning 8000, error persistent.
	 * @return {{dismiss: Function}} Handle to close the toast early.
	 */
	function toast( opts ) {
		opts = opts || {};

		var id = opts.id || ( 'vakanssi-toast-' + ( ++toastSeq ) );
		var tone = opts.tone || 'info';
		var ms = undefined === opts.autoDismiss ? toneDefaultMs( tone ) : opts.autoDismiss;

		var existing = findToast( id );
		if ( existing && existing.timer ) {
			clearTimeout( existing.timer );
		}

		var entry = {
			id: id,
			message: opts.message,
			tone: tone,
			actions: opts.actions || [],
			timer: null,
		};

		if ( ! isPersistent( ms ) ) {
			entry.timer = setTimeout( function () { dismiss( id ); }, ms );
		}

		toasts = toasts.filter( function ( t ) { return t.id !== id; } ).concat( [ entry ] );

		ensureRegion();
		renderRegion();

		return { dismiss: function () { dismiss( id ); } };
	}

	/* ----------------------------------------------------------------------
	 * sprintfBdi / sessionExpiredToast — originated in pipeline.js (Task B3)
	 * for its own move-conflict banner + toast, then needed verbatim by other
	 * islands (interviews.js, Task B5) for their own conflict surfaces. Moved here rather than copy-pasted a second/third
	 * time; pipeline.js now aliases its local names to these (see its
	 * top-of-file `var sprintfBdi = shared.ui.sprintfBdi;`) so its many
	 * existing call sites didn't need touching.
	 * -------------------------------------------------------------------- */

	/**
	 * Build a translated message as a small node array, wrapping selected
	 * interpolated values in `<bdi>` — bidirectional-isolation for a
	 * person's name, so it can't visually corrupt the sentence it sits
	 * inside under an RTL locale (he_IL is first-class here) regardless of
	 * which script the name itself is in.
	 *
	 * `format` uses ordinary positional `%1$s`/`%2$s`/… specifiers (like
	 * every other translatable string in these islands), so a translator
	 * stays free to reorder them for their language's grammar. This
	 * substitutes each value with a `@@BDI0@@`-shaped sentinel BEFORE
	 * handing the string to `sprintf()` — which resolves the translator's
	 * chosen order — then splits the RESULT on those sentinels, so every
	 * value lands in the right spot no matter what order the translation
	 * used.
	 *
	 * The sentence comes back as ONE inline `<span>` (in a one-item array, so
	 * callers that `.concat()` more text keep working). Its text and `<bdi>`
	 * pieces used to be separate children, and a flex container lays each
	 * child out as its own item: core's Snackbar content is
	 * `display: flex; justify-content: space-between`, so a toast naming a
	 * person read "Rita Recruiter | moved | Ann O'Brien | the list..." with
	 * the gaps spread out, and its button pushed past the edge.
	 *
	 * @param {string}    format   Translated sprintf format string.
	 * @param {string[]}  values   One entry per %1$s.. placeholder, in that order.
	 * @param {boolean[]} bdiFlags Same length as `values`; true wraps that value in `<bdi>`.
	 * @return {Array} One `<span>` holding the text and its `<bdi>` elements — valid `el()` children.
	 */
	function sprintfBdi( format, values, bdiFlags ) {
		// A marker built from plain, unmistakably-code-like ASCII (never a raw
		// escape sequence baked into the file) — natural-language translations
		// don't contain '@@BDI0@@'-shaped tokens, so this can't collide with
		// real translated text the way a bare digit or space run plausibly could.
		var sentinels = values.map( function ( v, i ) { return '@@BDI' + i + '@@'; } );
		var resolved = sprintf.apply( null, [ format ].concat( sentinels ) );
		var pieces = resolved.split( /@@BDI(\d+)@@/ );
		var nodes = [];
		for ( var i = 0; i < pieces.length; i++ ) {
			if ( 0 === i % 2 ) {
				if ( pieces[ i ] ) { nodes.push( pieces[ i ] ); }
			} else {
				var idx = parseInt( pieces[ i ], 10 );
				nodes.push( bdiFlags[ idx ] ? el( 'bdi', { key: 'bdi-' + i }, values[ idx ] ) : values[ idx ] );
			}
		}
		return [ el( 'span', { key: 'vakanssi-bdi-text', className: 'vakanssi-bdi-text' }, nodes ) ];
	}

	/**
	 * Persistent "session expired" error toast — every REST write across the
	 * admin islands that can fail with `err.sessionExpired` (an
	 * expired/invalid REST nonce; see api.js's decorate()) shows this exact
	 * toast. A hard reload is the only way to recover (it re-renders the
	 * page with a fresh nonce), so its one action just does that. Shared
	 * here so the Board/List/EditForm/notes/interviews write paths
	 * can't drift on the message text; the shared `id` also means a second
	 * expiry (e.g. two writes racing, possibly in different islands)
	 * replaces the same toast in place rather than stacking a duplicate — a
	 * dead session invalidates every subsequent request equally, so one
	 * persistent site-wide toast is right, not one per failed action.
	 *
	 * @return {void}
	 */
	function sessionExpiredToast() {
		toast( {
			id: 'vakanssi-session-expired',
			tone: 'error',
			message: __( 'Your session expired, so the change was not saved. Reload the page and sign in again.', 'vakanssi' ),
			actions: [ { label: __( 'Reload page', 'vakanssi' ), onClick: function () { window.location.reload(); } } ],
		} );
	}

	window.vakanssi.ui = {
		toast: toast,
		Banner: Banner,
		confirmDialog: confirmDialog,
		requestConfirm: requestConfirm,
		sprintfBdi: sprintfBdi,
		sessionExpiredToast: sessionExpiredToast,
	};
} )( window.wp );
