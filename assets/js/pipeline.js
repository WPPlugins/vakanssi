/**
 * Vakanssi — Candidate pipeline Kanban (build-free React island).
 *
 * Uses WordPress's bundled packages (wp.element / wp.apiFetch / wp.components /
 * wp.i18n) so it ships from source with no webpack build. Mounts on the
 * `vakanssi/v1` applications/stages/move REST endpoints. Drag a card to a column to
 * move a candidate; click a card to open the profile drawer.
 *
 * @package Vakanssi
 */
( function ( wp, settings ) {
	'use strict';

	var shared = window.vakanssi || {};

	if ( ! wp || ! wp.element || ! settings || ! shared.api || ! shared.ui ) {
		return;
	}

	var el = wp.element.createElement;
	var useState = wp.element.useState;
	var useEffect = wp.element.useEffect;
	var useRef = wp.element.useRef;
	var useLayoutEffect = wp.element.useLayoutEffect;
	var Fragment = wp.element.Fragment;
	var __ = wp.i18n.__;
	var sprintf = wp.i18n.sprintf;
	var _n = wp.i18n._n;
	var _nx = wp.i18n._nx;
	var Components = wp.components || {};
	var Spinner = Components.Spinner || function () { return el( 'span', null, '…' ); };
	var Button = Components.Button || 'button';
	var Modal = Components.Modal;

	// Shared admin modules (assets/js/api.js + ui.js, declared as the
	// `vakanssi-api` / `vakanssi-ui` script dependencies). The api client adds
	// the REST nonce + `vakanssi/v1/` prefix and decorates 409 conflicts as
	// `err.conflict`; the ui kit owns the branded confirm dialog and toasts.
	// `apiRaw` resolves to the raw Response (headers intact) for pagination.
	var api = shared.api.request;
	var apiRaw = shared.api.raw;
	var confirmDialog = shared.ui.confirmDialog;
	var requestConfirm = shared.ui.requestConfirm;
	// sprintfBdi/sessionExpiredToast originated here (Task B3) but moved to
	// ui.js (Task B5) once other islands (interviews.js) needed them too —
	// aliased under their original names so none of this file's existing
	// call sites (handleMoveConflict, detailsConflictMessage, Board/List/
	// EditForm's onError) needed to change.
	var sprintfBdi = shared.ui.sprintfBdi;
	var sessionExpiredToast = shared.ui.sessionExpiredToast;

	// Hard safety cap on how many pages load() will hydrate beyond the first
	// (10 pages * 100/page = 1000 applications). A board that large needs a
	// job filter — load() shows a dismissible notice when it hits this cap.
	var MAX_LOAD_PAGES = 10;

	/**
	 * Back/forward-cache staleness guard (list view only): a move or edit made
	 * from the Board also stales any List page already frozen in the browser's
	 * bfcache. `markDirty()` arms a per-tab flag; the list mount (bottom of this
	 * file) reloads once when it's restored from bfcache with the flag set, then
	 * clears it. The flag is also cleared unconditionally on every real load, so
	 * it only ever fires the one reload it's meant for and never loops.
	 */
	var DIRTY_FLAG = 'vakanssiPipelineDirty';

	function markDirty() {
		try {
			window.sessionStorage.setItem( DIRTY_FLAG, '1' );
		} catch ( e ) {
			// Ignore: nothing to persist to (private mode / storage disabled).
		}
	}

	try {
		window.sessionStorage.removeItem( DIRTY_FLAG );
	} catch ( e ) {
		// Ignore: nothing to clear.
	}

	/**
	 * Read a boolean flag from the wp_localize_script'd settings object.
	 *
	 * wp_localize_script() casts every top-level scalar to a string, so PHP
	 * `true` arrives as "1" and `false` as "" (docs audit #17: the drawer
	 * tested `false !== settings.canEmail`, which "" always passes, and
	 * offered Send email with the Email module off). Any of "", "0", 0 and
	 * false reads as false; an ABSENT flag reads as `absent`, for the cases
	 * where a page localized by older PHP should keep the old behaviour.
	 *
	 * @param {*}       value  The localized value.
	 * @param {boolean} absent What an absent (undefined/null) flag means.
	 * @return {boolean} The flag.
	 */
	function localizedFlag( value, absent ) {
		if ( undefined === value || null === value ) {
			return absent;
		}
		return ! ( false === value || '' === value || '0' === value || 0 === value );
	}

	/**
	 * The candidate profile drawer (rendered as a modal).
	 */
	/**
	 * Extension slot: extra drawer panels contributed via wp.hooks (the Notes
	 * and Interviews modules use it, and so can an add-on). Each becomes its
	 * own tab in the drawer workspace.
	 *
	 * Returns an array of `{ id, title, node }` descriptors (empty when nothing
	 * contributes). Modules may contribute either a titled descriptor — the first-party
	 * shape — or, for backward compatibility, a bare React element, which is
	 * wrapped under a generic "Details" tab.
	 *
	 * Helpers carry `reload` and `setDirty( id, dirty )`. A panel that holds
	 * unsaved work MUST report it through `setDirty`, or closing the drawer and
	 * stepping to the next candidate will discard it without asking: the drawer
	 * cannot see inside a panel's own state, so silence reads as "nothing to lose".
	 *
	 * @param {Object} data    Drawer payload.
	 * @param {Object} helpers Helpers passed to panels (`{ reload, setDirty }`).
	 * @return {Array} Panel descriptors.
	 */
	/**
	 * Extension slot: compact sections contributed to the identity rail via
	 * wp.hooks. Rail sections are for small,
	 * always-relevant metadata widgets — anything with real depth belongs in a
	 * drawer panel (tab) instead.
	 *
	 * @param {Object} data    Drawer payload.
	 * @param {Object} helpers Helpers passed to sections (e.g. reload).
	 * @return {Array} `{ id, node }` descriptors (empty when nothing contributes).
	 */
	function railSections( data, helpers ) {
		if ( ! wp.hooks || ! wp.hooks.applyFilters ) {
			return [];
		}
		var sections = wp.hooks.applyFilters( 'vakanssi.pipeline.rail_sections', [], data, helpers );
		return ( sections || [] ).filter( function ( s ) {
			return s && s.node;
		} );
	}

	/**
	 * Extension slot: compact controls in the drawer HEADER state strip, for
	 * always-glanceable application-state widgets that belong beside
	 * status/rating, never behind a tab. Same `{ id, node }` shape as rail
	 * sections.
	 *
	 * @param {Object} data    Drawer payload.
	 * @param {Object} helpers Helpers passed to controls (e.g. reload).
	 * @return {Array} `{ id, node }` descriptors.
	 */
	function headerControls( data, helpers ) {
		if ( ! wp.hooks || ! wp.hooks.applyFilters ) {
			return [];
		}
		var controls = wp.hooks.applyFilters( 'vakanssi.pipeline.header_controls', [], data, helpers );
		return ( controls || [] ).filter( function ( c ) {
			return c && c.node;
		} );
	}

	/**
	 * Extension slot: sections in the Details tab. For
	 * person-level metadata shown alongside the candidate's profile fields. Same
	 * `{ id, node }` shape as rail sections.
	 *
	 * @param {Object} data    Drawer payload.
	 * @param {Object} helpers Helpers passed to sections (e.g. reload).
	 * @return {Array} `{ id, node }` descriptors.
	 */
	function detailsSections( data, helpers ) {
		if ( ! wp.hooks || ! wp.hooks.applyFilters ) {
			return [];
		}
		var sections = wp.hooks.applyFilters( 'vakanssi.pipeline.details_sections', [], data, helpers );
		return ( sections || [] ).filter( function ( s ) {
			return s && s.node;
		} );
	}

	function drawerPanels( data, helpers ) {
		if ( ! wp.hooks || ! wp.hooks.applyFilters ) {
			return [];
		}
		var panels = wp.hooks.applyFilters( 'vakanssi.pipeline.drawer_panels', [], data, helpers );
		if ( ! panels || ! panels.length ) {
			return [];
		}
		return panels.map( function ( p, i ) {
			// Titled descriptor { id, title, node } (first-party) vs. a bare
			// element (legacy / third-party) — the presence of `.node` tells
			// them apart since a React element never carries that key.
			if ( p && p.node ) {
				// `count` is optional: a panel that reports one gets the same badge
				// the Activity tab uses. Absent or 0 renders nothing.
				return { id: p.id || ( 'panel-' + i ), title: p.title || __( 'Details', 'vakanssi' ), count: p.count || null, node: p.node };
			}
			return { id: ( p && p.key ) || ( 'panel-' + i ), title: __( 'Details', 'vakanssi' ), node: p };
		} );
	}

	/**
	 * Minimal tab strip for the drawer workspace. Every panel stays mounted —
	 * inactive ones get the `hidden` attribute — so a panel's in-progress state
	 * (a half-typed note, an open scheduling form) survives tab switches, which
	 * a render-prop TabPanel would discard. Keyboard: ←/→ move between tabs.
	 *
	 * @param {Object} props { tabs: [{ id, title, count, content }], initial }
	 * @return {Object} Element.
	 */
	/**
	 * Index of the tab with this id, or 0 when it is absent from this tab set.
	 *
	 * @param {Array}  tabs Tab descriptors.
	 * @param {string} id   Tab id to look for.
	 * @return {number} Index to open at.
	 */
	/**
	 * Whether wp-admin is rendering right to left.
	 *
	 * Used to flip which arrow key means "forward": in RTL the visually-next
	 * candidate sits to the LEFT, so mapping ArrowRight to next unconditionally
	 * would step backwards for every he_IL operator.
	 *
	 * @return {boolean} True under an RTL locale.
	 */
	function isRtlAdmin() {
		return 'rtl' === ( document.documentElement.getAttribute( 'dir' ) || '' )
			|| ( document.body && document.body.classList.contains( 'rtl' ) );
	}

	function tabIndexById( tabs, id ) {
		if ( ! id ) { return 0; }
		for ( var i = 0; i < tabs.length; i++ ) {
			if ( tabs[ i ].id === id ) { return i; }
		}
		return 0;
	}

	function Tabs( props ) {
		var tabs = props.tabs;
		var activeState = useState( props.initial || 0 );
		var active = activeState[ 0 ] < tabs.length ? activeState[ 0 ] : 0;
		var setActive = activeState[ 1 ];

		// Report by id, never by index: the tab set differs per candidate (Details
		// appears only when a module contributes a section, optional panels vary
		// by installed modules and by payload), so an index means nothing to the caller.
		function goTo( next ) {
			setActive( next );
			if ( props.onActiveChange && tabs[ next ] ) {
				props.onActiveChange( tabs[ next ].id );
			}
		}

		function onKeyDown( e ) {
			var dir = 'ArrowRight' === e.key ? 1 : ( 'ArrowLeft' === e.key ? -1 : 0 );
			if ( ! dir ) { return; }
			e.preventDefault();
			var next = ( active + dir + tabs.length ) % tabs.length;
			goTo( next );
			var btn = e.currentTarget.querySelectorAll( '.vakanssi-tab' )[ next ];
			if ( btn ) { btn.focus(); }
		}

		return el( 'div', { className: 'vakanssi-drawer-workspace' },
			el( 'div', { className: 'vakanssi-drawer-tabs', role: 'tablist', 'aria-label': __( 'Candidate detail sections', 'vakanssi' ), onKeyDown: onKeyDown },
				tabs.map( function ( t, i ) {
					return el( 'button', {
						key: t.id,
						type: 'button',
						role: 'tab',
						id: 'vakanssi-tab-' + t.id,
						className: 'vakanssi-tab' + ( i === active ? ' is-active' : '' ),
						'aria-selected': i === active ? 'true' : 'false',
						'aria-controls': 'vakanssi-tabpanel-' + t.id,
						tabIndex: i === active ? 0 : -1,
						onClick: function () { goTo( i ); },
					},
						t.title,
						t.count ? el( 'span', { className: 'vakanssi-tab-count' }, t.count ) : null
					);
				} )
			),
			tabs.map( function ( t, i ) {
				return el( 'div', {
					key: t.id,
					role: 'tabpanel',
					id: 'vakanssi-tabpanel-' + t.id,
					className: 'vakanssi-tabpanel',
					'aria-labelledby': 'vakanssi-tab-' + t.id,
					hidden: i !== active,
				}, t.content );
			} )
		);
	}

	/**
	 * A drawer empty-state card: a dashed placeholder that holds the space when a
	 * section has no data, instead of the section vanishing. Admin-toned echo of
	 * the front-end `.vakanssi-jobs-empty` pattern.
	 *
	 * @param {string} title Short heading.
	 * @param {string} sub   One-line explanation.
	 * @return {Object} Element.
	 */
	function emptyState( title, sub ) {
		return el( 'div', { className: 'vakanssi-empty' },
			el( 'span', { className: 'vakanssi-empty-title' }, title ),
			sub ? el( 'span', { className: 'vakanssi-empty-sub' }, sub ) : null
		);
	}

	/**
	 * Small inline stroke icons for the identity rail contact rows (never emoji,
	 * so they render and theme consistently). Decorative — the adjacent text
	 * carries the meaning.
	 *
	 * @param {string} d Path data.
	 * @return {Object} SVG element.
	 */
	function railIcon( d ) {
		return el( 'svg', {
			className: 'vakanssi-icon',
			viewBox: '0 0 24 24',
			width: 15,
			height: 15,
			fill: 'none',
			stroke: 'currentColor',
			strokeWidth: 1.7,
			strokeLinecap: 'round',
			strokeLinejoin: 'round',
			'aria-hidden': 'true',
			focusable: 'false',
			// fill on each path, not only the <svg>: a presentation attribute
			// loses to any stylesheet `svg { fill: … }` rule, which painted
			// closed paths (mail/phone/pin) as solid shapes.
		}, d.split( '|' ).map( function ( seg, i ) { return el( 'path', { key: i, d: seg, fill: 'none' } ); } ) );
	}

	var ICON_MAIL = 'M3 5h18v14H3z|m3 7 9 6 9-6';
	var ICON_PHONE = 'M4 4h4l2 5-3 2a12 12 0 0 0 6 6l2-3 5 2v4a2 2 0 0 1-2 2A17 17 0 0 1 2 6a2 2 0 0 1 2-2z';
	var ICON_PIN = 'M12 21s7-6.2 7-11a7 7 0 1 0-14 0c0 4.8 7 11 7 11z|M12 12.4a2.4 2.4 0 1 0 0-4.8 2.4 2.4 0 0 0 0 4.8z';
	var ICON_LINK = 'M11 5.5 12.5 4a4 4 0 0 1 5.7 5.7L16.5 11.2|M13 18.5 11.5 20a4 4 0 0 1-5.7-5.7L7.5 12.8|M9 15l6-6';
	var ICON_INFO = 'M12 21a9 9 0 1 0 0-18 9 9 0 0 0 0 18z|M12 11v5|M12 8h.01';

	/**
	 * Inline edit form for contact details + source (drawer edit mode).
	 *
	 * Contact fields live on the shared candidate row — the hint below the
	 * fields says so honestly. Errors from the REST route render next to the
	 * email field when email-related, else above the buttons.
	 *
	 * `save()` only ever POSTs the fields that differ from `props.original`
	 * (dirtyDetailFields() — the seed values Profile.startEdit() snapshotted
	 * when this edit session began) plus `expected_details_version`, the
	 * optimistic-concurrency precondition ApplicationDetailsService::update()
	 * checks against the live row. A stale write comes back as a 409
	 * (`err.conflict`) instead of silently reverting whatever a teammate
	 * changed on a field this form never touched; the resulting banner
	 * offers a field-scoped last-write-wins override ("Save my changes", no
	 * precondition — still only the fields THIS form actually changed) or
	 * discarding this form's edits for the teammate's fresh values
	 * ("Discard mine and load theirs").
	 *
	 * The save is tied to the record it was fired for, through the parent's
	 * request sequence (`currentSeq()` / `isCurrentRequest()` — Profile's
	 * `reqSeqRef` idiom). Unmounting is NOT that guard: `resetForApplication()`
	 * does call `exitEdit()`, so this component is gone by the time a slow save
	 * answers, but the promise closure still holds the parent's `onSaved`, whose
	 * `setData()` is a stable setter on a Profile that never remounted. Without
	 * the sequence check a save fired for one candidate repainted the NEXT
	 * candidate's open drawer with the first one's title, contact details and CV
	 * links.
	 *
	 * @param {Object} props { id, form, original, detailsVersion, currentSeq(), isCurrentRequest(seq), onChange(key,value), onCancel(), onSaved(payload), onDiscardConflict(current) }
	 * @return {Object} Element.
	 */
	function EditForm( props ) {
		var savingState = useState( false );
		var saving = savingState[ 0 ];
		var setSaving = savingState[ 1 ];

		var errorState = useState( null );
		var error = errorState[ 0 ];
		var setError = errorState[ 1 ];

		// A still-open 409 conflict from the last save attempt — { name,
		// current } or null. `name` is the attributed teammate's display name
		// (best-effort — see AbstractController::conflict_response() — so may
		// be null); `current` is the fresh drawer payload the 409 carried,
		// the same shape Profile.load() consumes.
		var conflictState = useState( null );
		var conflict = conflictState[ 0 ];
		var setConflict = conflictState[ 1 ];

		/**
		 * The keys of the fields this form shows a field error under.
		 *
		 * @return {string[]} Field keys.
		 */
		function markableFields() {
			var keys = [ 'first_name', 'last_name', 'email', 'phone', 'source', 'country' ];
			if ( settings.enableLinkedin ) { keys.push( 'linkedin_url' ); }
			return keys;
		}

		/**
		 * The error a field shows, when the last save's refusal named it.
		 *
		 * @param {string} key Field key.
		 * @return {?Object} { message, id } or null.
		 */
		function fieldError( key ) {
			return error && error.field === key ? { message: error.message, id: 'vakanssi-edit-' + key + '-err' } : null;
		}

		function field( key, label, type, full ) {
			var id = 'vakanssi-edit-' + key;
			var err = fieldError( key );
			return el( 'p', { className: 'vakanssi-edit-field' + ( full ? ' vakanssi-edit-field--full' : '' ) },
				el( 'label', { htmlFor: id }, label ),
				el( 'input', {
					id: id,
					type: type || 'text',
					// A phone number is an LTR run (its "+" leads), as the
					// apply form and Add application print it.
					dir: 'tel' === type ? 'ltr' : undefined,
					value: props.form[ key ],
					'aria-invalid': err ? 'true' : undefined,
					'aria-describedby': err ? err.id : undefined,
					onChange: function ( e ) { props.onChange( key, e.target.value ); },
				} ),
				err ? el( 'span', { className: 'vakanssi-edit-error', id: err.id, role: 'alert' }, err.message ) : null
			);
		}

		function countrySelect() {
			var id = 'vakanssi-edit-country';
			var countries = settings.countries || {};
			var options = [ el( 'option', { key: '_none', value: '' }, __( 'No country', 'vakanssi' ) ) ];
			Object.keys( countries ).forEach( function ( code ) {
				options.push( el( 'option', { key: code, value: code }, countries[ code ] ) );
			} );
			var err = fieldError( 'country' );
			return el( 'p', { className: 'vakanssi-edit-field vakanssi-edit-field--full' },
				el( 'label', { htmlFor: id }, __( 'Country', 'vakanssi' ) ),
				el( 'select', {
					id: id,
					value: props.form.country || '',
					'aria-invalid': err ? 'true' : undefined,
					'aria-describedby': err ? err.id : undefined,
					onChange: function ( e ) { props.onChange( 'country', e.target.value ); },
				}, options ),
				err ? el( 'span', { className: 'vakanssi-edit-error', id: err.id, role: 'alert' }, err.message ) : null
			);
		}

		/**
		 * POST the fields that differ from `props.original` — see
		 * dirtyDetailFields(). `withPrecondition` false is the conflict
		 * banner's "Save my changes" last-write-wins override: the user has
		 * already SEEN a teammate's fresher values (the banner) and chosen to
		 * overwrite anyway, so this retry omits `expected_details_version` and
		 * can't 409 again on the same stale token — but it still only ever
		 * sends the fields THIS form actually changed, so it can't clobber
		 * some OTHER field the same teammate touched.
		 *
		 * @param {boolean} [withPrecondition] Attach expected_details_version. Default true.
		 * @return {void}
		 */
		function doSave( withPrecondition ) {
			var data = dirtyDetailFields( props.form, props.original );
			if ( ! Object.keys( data ).length ) {
				// Frozen behavior: nothing actually changed, so just close the
				// form — identical to what Cancel does when nothing is dirty
				// (no request, no confirm).
				props.onCancel();
				return;
			}

			setSaving( true );
			setError( null );
			// Clear any stale banner up front: either this retry succeeds (the
			// banner's job is done) or a genuinely new conflict repopulates it
			// below — either way the stale one must not linger through the
			// in-flight request.
			setConflict( null );

			if ( false !== withPrecondition ) {
				data.expected_details_version = props.detailsVersion;
			}

			// Captured before the request, checked in BOTH halves — see the
			// component docblock and Profile.isCurrentRequest().
			var seq = props.currentSeq();

			api( 'applications/' + props.id + '/details', { method: 'POST', data: data } )
				.then( function ( payload ) {
					// `saving` is this form's OWN state, and this form is torn
					// down with the record it was opened on, so clearing it can
					// never reach another candidate's drawer — unlike Profile's
					// shared fileBusy, which is exactly why uploadFile/removeFile
					// return BEFORE clearing theirs. Clearing it ahead of the
					// guard matters because the sequence is also bumped by an
					// ordinary same-record load() (a rail action's error
					// recovery, or a banner's Refresh action): the save is
					// then correctly dropped, but the button must not be left
					// spinning with nothing to resolve it.
					setSaving( false );
					if ( ! props.isCurrentRequest( seq ) ) { return; }
					props.onSaved( payload );
				} )
				.catch( function ( err ) {
					setSaving( false );
					if ( ! props.isCurrentRequest( seq ) ) { return; }

					if ( err && err.conflict ) {
						setConflict( {
							name: ( err.conflict.changedBy && err.conflict.changedBy.name ) || null,
							bySelf: !! err.conflict.bySelf,
							cause: ( err.data && err.data.cause ) || null,
							current: err.conflict.current,
						} );
						return;
					}

					if ( err && err.sessionExpired ) {
						sessionExpiredToast();
						return;
					}

					// A refusal about one field names it in its data (`field`,
					// CandidateContactService) and is shown under that field;
					// one this form does not show, or no field, below the grid.
					var named = err && err.data && 'string' === typeof err.data.field ? err.data.field : '';
					setError( {
						message: err && err.message ? err.message : __( 'Could not save the changes.', 'vakanssi' ),
						field: named && markableFields().indexOf( named ) > -1 ? named : '',
					} );
				} );
		}

		function save() {
			doSave( true );
		}

		return el( 'div', { className: 'vakanssi-drawer-editform' },
			// A stale-details conflict (409): a teammate changed the shared
			// candidate row while this form was open. Sits above the grid
			// it's warning about — same idiom as the drawer's move-conflict
			// banner (handleMoveConflict) under the stage bar.
			conflict
				? el( shared.ui.Banner, {
					tone: 'warning',
					role: 'alert',
					actions: [
						{
							label: __( 'Save my changes', 'vakanssi' ),
							variant: 'primary',
							onClick: function () { doSave( false ); },
						},
						{
							label: __( 'Discard mine and load theirs', 'vakanssi' ),
							onClick: function () { props.onDiscardConflict( conflict.current ); },
						},
					],
				}, detailsConflictMessage( conflict.name, conflict.bySelf, conflict.cause ) )
				: null,
			// Two-up field grid (name/contact pairs) that collapses to one column
			// on narrow screens; Source spans the full width as the odd field.
			el( 'div', { className: 'vakanssi-edit-grid' },
				field( 'first_name', __( 'First name', 'vakanssi' ) ),
				field( 'last_name', __( 'Last name', 'vakanssi' ) ),
				field( 'email', __( 'Email', 'vakanssi' ), 'email' ),
				field( 'phone', __( 'Phone', 'vakanssi' ), 'tel' ),
				field( 'source', __( 'Source', 'vakanssi' ), 'text', true ),
				settings.enableLinkedin ? field( 'linkedin_url', __( 'LinkedIn URL', 'vakanssi' ), 'url', true ) : null,
				countrySelect()
			),
			el( 'p', { className: 'vakanssi-edit-hint' }, __( 'Contact details apply to this candidate everywhere.', 'vakanssi' ) ),
			error && ! error.field
				? el( 'p', { className: 'vakanssi-edit-error', role: 'alert' }, error.message )
				: null,
			el( 'p', null,
				el( Button, { variant: 'primary', isSmall: true, isBusy: saving, disabled: saving, onClick: save }, __( 'Save', 'vakanssi' ) ),
				el( Button, { variant: 'secondary', isSmall: true, style: { marginInlineStart: '6px' }, onClick: props.onCancel }, __( 'Cancel', 'vakanssi' ) )
			)
		);
	}

	/*
	 * The one ordering rule for an application's stage, for the card and the
	 * drawer and every producer (a GET, a move's answer or conflict copy, a
	 * live row): the higher `stage_version` wins. Every write of the stage or
	 * the status raises it by one on the server, so an equal version is the
	 * same state and there are no ties. Without a version on either side
	 * (a page served before the server had the column), the newer
	 * `updated_at` wins, and the same second goes by arrival order. Null when
	 * neither is known: the caller keeps its arrival-order rule.
	 *
	 * @param {Object} next { v, at }.
	 * @param {Object} cur  { v, at }.
	 * @return {?string} 'take', 'keep' or 'same'.
	 */
	function stageVerdict( next, cur ) {
		if ( isVersion( next.v ) && isVersion( cur.v ) ) {
			if ( next.v === cur.v ) { return 'same'; }
			return next.v > cur.v ? 'take' : 'keep';
		}
		var a = next.at ? String( next.at ) : '';
		var b = cur.at ? String( cur.at ) : '';
		if ( ! a || ! b ) { return null; }
		return a < b ? 'keep' : 'take';
	}

	/**
	 * Whether a value is a row version (a non-negative integer).
	 *
	 * @param {*} v Value.
	 * @return {boolean} True for a version.
	 */
	function isVersion( v ) {
		return 'number' === typeof v && v >= 0 && Math.floor( v ) === v;
	}

	/**
	 * The stage facts of an application row or payload, as stageVerdict()
	 * reads them.
	 *
	 * @param {Object} app Application row.
	 * @return {Object} { v, at, stageId, status }.
	 */
	function stageFacts( app ) {
		return { v: app.stage_version, at: app.updated_at ? String( app.updated_at ) : '', stageId: app.stage_id, status: app.status || '' };
	}

	/**
	 * The same rule for a row's name and email, on its `details_key`: the
	 * application's and the candidate's details counters, compared in that
	 * order. Neither ever goes down (a candidate merge raises the
	 * application's), so a higher key is a newer name and email. Without a
	 * key on either side, the newer `updated_at` wins; with neither, the row
	 * is taken (arrival order).
	 *
	 * @param {Object} next { key, at }.
	 * @param {Object} cur  { key, at }.
	 * @return {string} 'take', 'keep' or 'same'.
	 */
	function detailsVerdict( next, cur ) {
		var a = next.key;
		var b = cur.key;
		if ( Array.isArray( a ) && Array.isArray( b ) && 2 === a.length && 2 === b.length ) {
			if ( a[ 0 ] !== b[ 0 ] ) { return a[ 0 ] > b[ 0 ] ? 'take' : 'keep'; }
			if ( a[ 1 ] !== b[ 1 ] ) { return a[ 1 ] > b[ 1 ] ? 'take' : 'keep'; }
			return 'same';
		}
		var at = next.at ? String( next.at ) : '';
		var bt = cur.at ? String( cur.at ) : '';
		return at && bt && at < bt ? 'keep' : 'take';
	}

	function Profile( props ) {
		var state = useState( null );
		var data = state[ 0 ];
		var setData = state[ 1 ];
		// The committed payload, for the stage-tie check outside setData().
		var dataRef = useRef( null );
		dataRef.current = data;

		/**
		 * Invalidates responses belonging to an application this drawer has left.
		 *
		 * Profile never remounts across an id change, so a request fired for
		 * candidate A resolves happily into candidate B's open drawer: a slow GET
		 * repainted A's rail, CV links and timeline under B's id, and an in-flight
		 * file, resend or send response spliced A's payload into B. The first is a
		 * PII disclosure (A's CV download links, shown on B), the rest are writes
		 * aimed at the wrong record.
		 *
		 * Bumped by every load() and by every id change, so anything captured
		 * before the swap can tell that it is stale. Same idiom as the Board's
		 * `loadSeqRef`.
		 */
		var reqSeqRef = useRef( 0 );

		/**
		 * The tab this operator was last working in, kept BY ID and deliberately
		 * excluded from resetForApplication().
		 *
		 * Swapping applications unmounts the whole drawer body (data goes null, so
		 * the Spinner replaces it), which resets the tab strip to Overview. That is
		 * survivable when jumping to a related application now and then; it is not
		 * survivable once an operator is stepping through a queue, where it would
		 * cost two clicks per candidate to get back to the tab they are working in.
		 * This is a view preference, not application data, so it rides across.
		 */
		var lastTabState = useState( '' );
		var lastTabId = lastTabState[ 0 ];
		var setLastTabId = lastTabState[ 1 ];

		/**
		 * True when the caller's captured sequence is still the current one.
		 *
		 * @param {number} seq Value of `reqSeqRef.current` when the request began.
		 * @return {boolean} Whether the response may still be applied.
		 */
		function isCurrentRequest( seq ) {
			return seq === reqSeqRef.current;
		}

		// Transient "Moved to <stage>" confirmation. The Board sets
		// props.movedStageId/Name after a *confirmed* move (so the lost/won
		// email-confirm path can't flash it early). It is a toast, not a row in
		// the drawer: a row between the stage bar and the panes pushed both panes
		// down when it appeared and pulled them back up 4 s later, under the
		// operator's pointer. The stage bar already shows the new stage as current.
		var movedToastRef = useRef( null );
		useEffect( function () {
			function retire() {
				if ( movedToastRef.current && movedToastRef.current.dismiss ) {
					movedToastRef.current.dismiss();
				}
				movedToastRef.current = null;
			}
			if ( ! props.movedStageId || ! props.movedStageName ) {
				// Includes the swap case: the host zeroes movedStageId the moment
				// the drawer opens a different application, and the previous
				// candidate's "Moved to <stage>" must not stay up over the new one.
				retire();
				return undefined;
			}
			movedToastRef.current = shared.ui.toast( {
				id: 'vakanssi-drawer-moved',
				tone: 'success',
				message: sprintf( /* translators: %s: destination pipeline stage name. */ __( 'Moved to %s', 'vakanssi' ), props.movedStageName ),
			} );
			return undefined;
			// props.id is in the deps for the rare commit where the id changes while
			// movedStageId happens to hold the same non-zero value.
		}, [ props.movedStageId, props.movedStageName, props.id ] );
		// Closing the drawer retires it too.
		useEffect( function () {
			return function () {
				if ( movedToastRef.current && movedToastRef.current.dismiss ) {
					movedToastRef.current.dismiss();
				}
			};
		}, [] );

		// The host's latest server-known stage for THIS app (a confirmed move's
		// response, or a conflict's fresh GET), adopted into the drawer's own
		// payload so the stage bar and the next move's CAS precondition read
		// the same, current value. Keyed on `seq`, not the stage id, so moving
		// back to a stage it was in before still applies. A later drawer GET
		// or save simply overwrites it with fresher data.
		var knownStageSeq = props.knownStage ? props.knownStage.seq : 0;
		// The latest value, readable from inside an in-flight GET's callback.
		var knownStageRef = useRef( null );
		knownStageRef.current = props.knownStage || null;

		/**
		 * How a host's stage push compares with a payload (stageVerdict()), or
		 * 'keep' when it is for another application.
		 *
		 * @param {Object|null} payload Drawer payload.
		 * @param {Object|null} known   { id, stageId, status, stageVersion, updatedAt, seq }.
		 * @return {?string} Verdict.
		 */
		function knownVerdict( payload, known ) {
			if ( ! payload || ! payload.application || ! known || payload.application.id !== known.id ) {
				return 'keep';
			}
			return stageVerdict( { v: known.stageVersion, at: known.updatedAt }, stageFacts( payload.application ) );
		}

		/**
		 * A drawer payload with the host's server-known stage (and status, which
		 * a move into a won/lost stage changes too) applied, or the payload
		 * itself when the push is older (knownVerdict()). A push with no
		 * version or stamp is applied, as before.
		 *
		 * @param {Object|null} payload Drawer payload.
		 * @param {Object|null} known   { id, stageId, status, stageVersion, updatedAt, seq }.
		 * @return {Object|null} Payload.
		 */
		function withKnownStage( payload, known ) {
			var verdict = knownVerdict( payload, known );
			if ( 'keep' === verdict ) {
				return payload;
			}
			var patch = {};
			if ( payload.application.stage_id !== known.stageId ) {
				patch.stage_id = known.stageId;
			}
			if ( known.status && payload.application.status !== known.status ) {
				patch.status = known.status;
			}
			if ( known.updatedAt && known.updatedAt !== payload.application.updated_at ) {
				patch.updated_at = known.updatedAt;
			}
			if ( isVersion( known.stageVersion ) && known.stageVersion !== payload.application.stage_version ) {
				patch.stage_version = known.stageVersion;
			}
			// The move's own answer carries the timeline as it stood when the
			// move was written (its "Moved to <stage>" row), so the Activity tab
			// shows the move without a refetch. A stage email is sent at the end
			// of that request, after the answer is built, so its row appears on
			// the next load of the drawer.
			var timeline = Array.isArray( known.timeline ) ? { timeline: known.timeline } : {};
			if ( ! Object.keys( patch ).length ) {
				return Object.keys( timeline ).length ? Object.assign( {}, payload, timeline ) : payload;
			}
			return Object.assign( {}, payload, timeline, { application: Object.assign( {}, payload.application, patch ) } );
		}

		// A layout effect, so React applies it before the browser paints: the
		// host's render that delivers a confirmed stage also unlocks the bar and
		// brings the position counter back, and a passive effect could let one
		// frame show that next to the old stage, still pressed (bug #13).
		useLayoutEffect( function () {
			var known = props.knownStage;
			if ( ! known || known.id !== props.id ) {
				return;
			}
			setData( function ( cur ) {
				return withKnownStage( cur, known );
			} );
			// eslint-disable-next-line react-hooks/exhaustive-deps
		}, [ knownStageSeq, props.id ] );

		var previewState = useState( {} );
		var previews = previewState[ 0 ];
		var setPreviews = previewState[ 1 ];

		function togglePreview( fileId ) {
			var next = Object.assign( {}, previews );
			next[ fileId ] = ! next[ fileId ];
			setPreviews( next );
		}

		var editState = useState( null ); // null = viewing; object = edit-form values.
		var form = editState[ 0 ];
		var setForm = editState[ 1 ];

		// The seed values startEdit() took when this edit session began — the
		// dirty-diff baseline EditForm.save() compares the live `form`
		// against (dirtyDetailFields()), so it posts only genuinely changed
		// fields and never a field this form never touched (which a teammate
		// may be concurrently editing). Kept as its own snapshot rather than
		// re-derived from `data` on demand, so a background `data` refresh
		// can't move the baseline out from under an in-progress edit either —
		// same reasoning as `form` living apart from `data` in the first place.
		var originalState = useState( null );
		var original = originalState[ 0 ];
		var setOriginal = originalState[ 1 ];

		function startEdit() {
			var seed = {
				first_name: ( data.candidate && data.candidate.first_name ) || '',
				last_name: ( data.candidate && data.candidate.last_name ) || '',
				email: ( data.candidate && data.candidate.email ) || '',
				phone: ( data.candidate && data.candidate.phone ) || '',
				source: sourceFieldValue( data.application ),
				linkedin_url: ( data.meta && data.meta.linkedin_url ) || '',
				country: ( data.meta && data.meta.country ) || '',
			};
			setForm( seed );
			setOriginal( seed );
		}

		// Leaves edit mode and drops the dirty-diff baseline together — the
		// only places `form` is ever cleared (here, and EditForm's onSaved
		// below) go through this, so `form`/`original` can never drift out of
		// lockstep.
		function exitEdit() {
			setForm( null );
			setOriginal( null );
		}

		function isDirty() {
			if ( ! form || ! data ) { return false; }
			return form.first_name !== ( ( data.candidate && data.candidate.first_name ) || '' )
				|| form.last_name !== ( ( data.candidate && data.candidate.last_name ) || '' )
				|| form.email !== ( ( data.candidate && data.candidate.email ) || '' )
				|| form.phone !== ( ( data.candidate && data.candidate.phone ) || '' )
				|| form.source !== sourceFieldValue( data.application )
				|| form.linkedin_url !== ( ( data.meta && data.meta.linkedin_url ) || '' )
				|| form.country !== ( ( data.meta && data.meta.country ) || '' );
		}

		/**
		 * Whether the composer holds real text. An empty `{subject:'',body:''}` is
		 * just an opened composer, not a draft: confirming on that would nag
		 * everyone who clicks "Send email" and changes their mind.
		 */
		function composeDirty() {
			return !! ( compose && ( compose.subject.trim() || compose.body.trim() ) );
		}

		/**
		 * Unsaved work living inside extension panels, keyed by panel id.
		 *
		 * A panel owns its own state, so the drawer cannot inspect it: the panel
		 * reports instead, through the `setDirty` helper handed to the
		 * `drawer_panels` filter. Held in a ref rather than state because it is
		 * read only at the moment somebody tries to leave, and re-rendering the
		 * whole drawer on every keystroke inside a panel would be absurd.
		 *
		 * Without this, requestLeave() protected only the drawer's OWN edit form
		 * and composer, so stepping to the next candidate with a half-filled
		 * panel form threw it away in silence. Cleared by resetForApplication(),
		 * since panels remount for the new application with no state at all.
		 */
		var panelDirtyRef = useRef( {} );

		/**
		 * Handed to extension panels so they can declare unsaved work.
		 *
		 * @param {string}  id    Panel id.
		 * @param {boolean} dirty Whether the panel holds unsaved changes.
		 * @return {void}
		 */
		function setPanelDirty( id, dirty ) {
			if ( ! id ) { return; }
			if ( dirty ) {
				panelDirtyRef.current[ id ] = true;
			} else {
				delete panelDirtyRef.current[ id ];
			}
		}

		function panelsDirty() {
			for ( var id in panelDirtyRef.current ) {
				if ( panelDirtyRef.current[ id ] ) { return true; }
			}
			return false;
		}

		function hasUnsavedWork() {
			return ( !! form && isDirty() ) || composeDirty() || panelsDirty();
		}

		/**
		 * Gate anything that abandons the application on screen: closing the
		 * drawer, and jumping to another application from Candidate history.
		 *
		 * Both used to bypass this. Closing only ever guarded the contact form, so
		 * a long unsent message was lost in silence; and the history links guarded
		 * nothing at all, which is how a half-typed edit or message survived the
		 * swap and was then written to, or sent to, the NEXT candidate.
		 *
		 * @param {Function} next What to do once there is nothing left to lose.
		 */
		function requestLeave( next ) {
			if ( ! hasUnsavedWork() ) {
				next();
				return;
			}
			var editing = !! form && isDirty();
			var drafting = composeDirty();
			var message = __( 'Discard unsaved changes?', 'vakanssi' );
			if ( editing && drafting ) {
				message = __( 'Discard your unsaved changes and your unsent message?', 'vakanssi' );
			} else if ( drafting && ! panelsDirty() ) {
				// Only when the message is ALL that would be lost: naming just the
				// message while a panel's note or form goes with it undersells the
				// discard.
				message = __( 'Discard the message you have not sent yet?', 'vakanssi' );
			}
			requestConfirm( setConfirmPending, {
				message: message,
				confirmLabel: __( 'Discard', 'vakanssi' ),
				cancelLabel: __( 'Keep editing', 'vakanssi' ),
				isDestructive: true,
				onConfirm: next,
			} );
		}

		function requestClose() {
			requestLeave( function () { props.onClose(); } );
		}

		/**
		 * onClick for a same-tab link that leaves the page from inside the drawer
		 * (the job title, the full profile, "See all"). Following one abandons
		 * the application as surely as closing does, and the page has no unload
		 * prompt, so with unsaved work it goes through the same guard and only
		 * navigates once confirmed. With nothing to lose, or on a modified click
		 * (new tab or window), the link behaves as a plain link.
		 *
		 * @param {Event} e Click event.
		 */
		function leaveByLink( e ) {
			if ( e.defaultPrevented || 0 !== e.button || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey ) { return; }
			if ( ! hasUnsavedWork() ) { return; }
			var href = e.currentTarget.href;
			e.preventDefault();
			requestLeave( function () { window.location.assign( href ); } );
		}

		function load() {
			reqSeqRef.current += 1;
			var mySeq = reqSeqRef.current;
			// A push that lands while this GET is out is judged against it by
			// knownVerdict(); one with no version or stamp applies only when it
			// came after this request went out.
			var startKnownSeq = knownStageRef.current ? knownStageRef.current.seq : 0;
			// The host's rating freshness token as this GET goes out, so
			// takeRating() can tell whether newer rating news arrived meanwhile.
			var ratingToken = props.ratingHost.token( props.id );
			api( 'applications/' + props.id )
				.then( function ( payload ) {
					if ( ! isCurrentRequest( mySeq ) ) { return; }
					var known = knownStageRef.current;
					var verdict = knownVerdict( payload, known );
					var shown = 'take' === verdict || ( null === verdict && known.seq > startKnownSeq ) ? withKnownStage( payload, known ) : payload;
					if ( shown && shown.application ) {
						// takeRating() decides whether this read's rating is the
						// freshest the host has (it may have taken newer news
						// while the GET was out). The drawer shows the host's
						// record, never the payload's rating field.
						takeRating( props.ratingHost, props.id, { source: 'read', rating: payload.application.rating, at: payload.application.updated_at, token: ratingToken } );
					}
					setData( shown );
					// D3: the server marks the application "viewed" (clearing
					// is_new) inside THIS GET (ViewTracker), so this is the point
					// where the host's own is_new marker should clear too — not
					// optimistically when the drawer opens, which left the client
					// dot cleared even if this request then failed.
					if ( props.onViewed ) {
						props.onViewed( props.id, payload );
					}
				} )
				.catch( function () {
					if ( ! isCurrentRequest( mySeq ) ) { return; }
					setData( false );
				} );
		}

		/**
		 * Drop every scrap of the previous application's session.
		 *
		 * Profile is rendered by both hosts with no `key`, so it does NOT remount
		 * when the open application changes: only `props.id` changes under it.
		 * Clearing `data` alone left the edit form, its dirty baseline, the message
		 * draft and any open confirm pointing at the previous candidate while every
		 * write path behind them (details/, emails/, files/, DELETE) had already
		 * switched to the new id. Typing into Edit details, jumping to a related
		 * application and pressing Save wrote one person's contact details onto
		 * another's record, with no warning and nothing to undo it.
		 *
		 * Nothing here legitimately survives an id change. All of it runs inside one
		 * effect, so React batches it and the drawer never paints a half-reset frame.
		 */
		function resetForApplication() {
			reqSeqRef.current += 1;
			setData( null );
			// Panels remount for the new application with no state, so anything
			// they had declared belongs to the candidate just left.
			panelDirtyRef.current = {};
			exitEdit();
			setCompose( null );
			setSending( false );
			setPreviews( {} );
			setActionErr( '' );
			setFileErr( '' );
			setFileBusy( false );
			setConfirmPending( null );
		}

		// Error-recovery calls to load() go direct (not through this effect), so
		// they still revert silently without a spinner flash.
		useEffect( function () {
			resetForApplication();
			load();
		}, [ props.id ] );

		// ---- Rating + withdraw/reopen -------------------------------------
		var actionErrState = useState( '' ); // rail-level error for the lightweight rating/status writes.
		var actionErr = actionErrState[ 0 ];
		var setActionErr = actionErrState[ 1 ];
		var confirmPendingState = useState( null ); // Pending Modal confirm, or null.
		var confirmPending = confirmPendingState[ 0 ];
		var setConfirmPending = confirmPendingState[ 1 ];

		function patchApplication( fields ) {
			setData( function ( cur ) {
				return cur ? Object.assign( {}, cur, { application: Object.assign( {}, cur.application, fields ) } ) : cur;
			} );
			markDirty();
		}

		// Both of the lightweight rail writes recover by calling load() (a
		// rating 409 instead adopts the rating it carries), and
		// load() bumps reqSeqRef itself. So an UNGUARDED stale recovery is worse
		// than a stale error message: it invalidates every request legitimately
		// in flight for the candidate now on screen (stranding their drawer on
		// its spinner), and then re-fetches the candidate the drawer already
		// left, straight over the top of them. The guard therefore has to come
		// before the load(), not just before the setState.
		//
		// The stars show the host's record (see createRatingHost()), or a
		// click of this page's own while its write is out; never the
		// payload's rating field. Every rating the drawer learns (the
		// stored value on success, the current one a 409 carries, its own
		// GET, an Edit details answer) goes to the record through
		// takeRating(), which tells this drawer. Every write sends the
		// rating it replaces as `expected_rating`, so a teammate's newer
		// score comes back as a 409 instead of being overwritten. Writes are
		// kept per application for the whole page, not per drawer (see
		// ratingWrites): this handle is how a refused write reaches the
		// drawer that shows its application now.
		var ratingTickState = useState( 0 );
		var setRatingTick = ratingTickState[ 1 ];
		function ratingChanged() {
			setRatingTick( function ( n ) { return n + 1; } );
		}
		useEffect( function () {
			return props.ratingHost.subscribe( function ( id ) {
				if ( id === props.id ) {
					ratingChanged();
				}
			} );
			// eslint-disable-next-line react-hooks/exhaustive-deps -- ratingChanged only uses a stable setter.
		}, [ props.ratingHost, props.id ] );

		/**
		 * The rating the drawer shows: a click still pending, else the record.
		 *
		 * @return {*} Rating, or undefined when none is recorded.
		 */
		function shownRating() {
			var pending = pendingRating( props.id );
			return undefined === pending ? props.ratingHost.ratingOf( props.id ) : pending;
		}

		// The drawer extension filters get the payload with the rating on
		// screen (a star click, or newer news the host took), not the one it
		// was loaded with. One object per payload and rating, so an
		// extension's effects keyed on `data` do not rerun on every render.
		var filterDataRef = useRef( null );
		function filterData() {
			var shown = shownRating();
			var last = filterDataRef.current;
			if ( ! last || last.data !== data || last.shown !== shown ) {
				filterDataRef.current = last = { data: data, shown: shown, out: undefined === shown ? data : Object.assign( {}, data, { application: Object.assign( {}, data.application, { rating: shown } ) } ) };
			}
			return last.out;
		}

		useEffect( function () {
			var handle = {
				id: props.id,
				fail: function ( message ) { setActionErr( message ); },
				reload: function () { load(); },
			};
			ratingDrawer = handle;
			return function () {
				if ( ratingDrawer === handle ) {
					ratingDrawer = null;
				}
			};
			// eslint-disable-next-line react-hooks/exhaustive-deps -- one handle per open application; its callbacks only use stable setters and this id.
		}, [ props.id ] );

		function setRating( n ) {
			var next = ( ratingValue( shownRating() ) === n ) ? 0 : n; // click the current top star to clear
			setActionErr( '' );
			var write = ratingWriteFor( props.id );
			write.host = props.ratingHost;
			if ( write.busy ) {
				write.queued = next;
			} else {
				// The stored value as recorded, not clamped: a row stored
				// outside the 0-4 scale is claimed by what it holds (see
				// ApplicationService::set_rating()).
				sendRatingWrite( props.id, next, parseInt( props.ratingHost.ratingOf( props.id ), 10 ) || 0 );
			}
			ratingChanged();
		}

		function setStatus( action ) {
			setActionErr( '' );
			var seq = reqSeqRef.current;
			api( 'applications/' + props.id + '/status', { method: 'POST', data: { action: action } } )
				.then( function ( res ) {
					if ( ! isCurrentRequest( seq ) ) { return; }
					patchApplication( isVersion( res.stage_version ) ? { status: res.status, stage_version: res.stage_version } : { status: res.status } );
					// The host's own copy (a board card, the List's record) has to
					// learn the new status too: a card still saying `withdrawn`
					// after a Reopen decided the next drag's email prompt wrongly.
					if ( props.onStatusChanged ) {
						props.onStatusChanged( props.id, res.status );
					}
				} )
				.catch( function ( err ) {
					if ( ! isCurrentRequest( seq ) ) { return; }
					setActionErr( ( err && err.message ) || __( 'The status could not be updated.', 'vakanssi' ) );
					load();
				} );
		}

		// `to` is the server's answer for where a resend of THIS row would
		// actually go (timeline `resend_to`), which for a candidate email is
		// their address as it stands today, not the address on the row. This
		// used to promise "the same recipient" while the server deliberately
		// resolved a different one, which is the whole point of the affordance
		// after somebody corrects a mistyped address. Falls back to the vaguer
		// wording only when the server could not resolve a target.
		function resendEmail( emailId, to ) {
			requestConfirm( setConfirmPending, {
				message: to
					? sprintf( /* translators: %s: recipient email address. */ __( 'Resend this email to %s?', 'vakanssi' ), to )
					: __( 'Resend this email?', 'vakanssi' ),
				confirmLabel: __( 'Resend', 'vakanssi' ),
				onConfirm: function () {
					setActionErr( '' );
					var seq = reqSeqRef.current;
					api( 'applications/' + props.id + '/emails/' + emailId + '/resend', { method: 'POST' } )
						.then( function ( res ) {
							if ( ! isCurrentRequest( seq ) ) { return; }
							if ( res && res.timeline ) {
								setData( function ( cur ) { return cur ? Object.assign( {}, cur, { timeline: res.timeline } ) : cur; } );
							}
							markDirty();
						} )
						.catch( function ( err ) {
							if ( ! isCurrentRequest( seq ) ) { return; }
							setActionErr( ( err && err.message ) || __( 'Could not resend the email.', 'vakanssi' ) );
						} );
				},
			} );
		}

		// Ad-hoc message composer (Activity tab).
		var composeState = useState( null ); // null, or { subject, body }.
		var compose = composeState[ 0 ];
		var setCompose = composeState[ 1 ];
		var sendingState = useState( false );
		var sending = sendingState[ 0 ];
		var setSending = sendingState[ 1 ];

		function sendCustomEmail() {
			if ( ! compose || ! compose.subject.trim() || ! compose.body.trim() ) { return; }
			setSending( true );
			var seq = reqSeqRef.current;
			api( 'applications/' + props.id + '/emails', { method: 'POST', data: { subject: compose.subject, body: compose.body } } )
				.then( function ( res ) {
					if ( ! isCurrentRequest( seq ) ) { return; }
					setSending( false );
					setCompose( null );
					if ( res && res.timeline ) {
						setData( function ( cur ) { return cur ? Object.assign( {}, cur, { timeline: res.timeline } ) : cur; } );
					}
					markDirty();
				} )
				.catch( function ( err ) {
					if ( ! isCurrentRequest( seq ) ) { return; }
					setSending( false );
					setActionErr( ( err && err.message ) || __( 'Could not send the message.', 'vakanssi' ) );
				} );
		}

		function ratingWidget() {
			var current = ratingValue( shownRating() );
			// `canRate` (EVALUATE_APPLICATION) is what the /rating route
			// requires; `canEdit` is a different capability that the Hiring
			// Manager role does not hold.
			if ( ! settings.canRate ) {
				return el( 'span', { className: 'vakanssi-rate' },
					el( 'span', { className: 'vakanssi-rate-label' }, __( 'Team rating', 'vakanssi' ) ),
					stars( current ) );
			}
			var buttons = [];
			for ( var n = 1; n <= 4; n++ ) {
				buttons.push( ( function ( v ) {
					return el( 'button', {
						key: v,
						type: 'button',
						className: 'vakanssi-rate-star' + ( v <= current ? ' is-on' : '' ),
						'aria-label': sprintf( /* translators: %d: star value. */ __( 'Rate %d of 4', 'vakanssi' ), v ),
						'aria-pressed': v <= current,
						onClick: function () { setRating( v ); },
					}, v <= current ? '★' : '☆' );
				}( n ) ) );
			}
			return el( 'span', { className: 'vakanssi-rate', role: 'group', 'aria-label': __( 'Team rating', 'vakanssi' ) },
				// Named on screen, not only to a screen reader. This is ONE shared
				// field anyone with edit rights overwrites; unlabelled, it can be
				// read as a formal assessment when it is a quick triage marker.
				el( 'span', { className: 'vakanssi-rate-label' }, __( 'Team rating', 'vakanssi' ) ),
				buttons );
		}

		// ---- Backend CV attach / remove -----------------------------------
		var fileBusyState = useState( false );
		var fileBusy = fileBusyState[ 0 ];
		var setFileBusy = fileBusyState[ 1 ];
		var fileErrState = useState( '' );
		var fileErr = fileErrState[ 0 ];
		var setFileErr = fileErrState[ 1 ];

		// Merge a fresh { files } payload into the drawer state without a full
		// reload; the List row's CV column is now stale, so arm the bfcache guard.
		function applyFiles( payload ) {
			setData( function ( cur ) {
				return cur ? Object.assign( {}, cur, { files: ( payload && payload.files ) || [] } ) : cur;
			} );
			markDirty();
		}

		function uploadFile( e ) {
			var input = e.target;
			var chosen = input.files && input.files[ 0 ];
			if ( ! chosen ) { return; }
			setFileErr( '' );
			setFileBusy( true );
			var body = new FormData();
			body.append( 'file', chosen );
			var seq = reqSeqRef.current;
			api( 'applications/' + props.id + '/files', { method: 'POST', body: body } )
				.then( function ( payload ) {
					// A CV list is the worst thing to splice into the wrong drawer:
					// the response carries per-file download links.
					if ( ! isCurrentRequest( seq ) ) { return; }
					setFileBusy( false );
					input.value = '';
					applyFiles( payload );
				} )
				.catch( function ( err ) {
					if ( ! isCurrentRequest( seq ) ) { return; }
					setFileBusy( false );
					input.value = '';
					setFileErr( ( err && err.message ) || __( 'The file could not be attached.', 'vakanssi' ) );
				} );
		}

		function removeFile( fileId, filename ) {
			requestConfirm( setConfirmPending, {
				message: sprintf( /* translators: %s: file name. */ __( 'Remove “%s”? This permanently deletes the file.', 'vakanssi' ), filename ),
				confirmLabel: __( 'Remove file', 'vakanssi' ),
				isDestructive: true,
				onConfirm: function () {
					setFileErr( '' );
					setFileBusy( true );
					var seq = reqSeqRef.current;
					api( 'applications/' + props.id + '/files/' + fileId, { method: 'DELETE' } )
						.then( function ( payload ) {
							if ( ! isCurrentRequest( seq ) ) { return; }
							setFileBusy( false );
							applyFiles( payload );
						} )
						.catch( function ( err ) {
							if ( ! isCurrentRequest( seq ) ) { return; }
							setFileBusy( false );
							setFileErr( ( err && err.message ) || __( 'The file could not be removed.', 'vakanssi' ) );
						} );
				},
			} );
		}

		// Permanently delete the whole application (destructive, irreversible). The
		// host (Board or List) removes the card/row and closes the drawer via
		// onDeleted; the server does the cascade. Gated on canDelete at the button.
		function deleteApplication() {
			requestConfirm( setConfirmPending, {
				message: __( 'Permanently delete this application? This also removes the candidate’s CV, notes, interviews and history for this application, and cannot be undone.', 'vakanssi' ),
				confirmLabel: __( 'Delete application', 'vakanssi' ),
				isDestructive: true,
				onConfirm: function () {
					setActionErr( '' );
					// A different shape from the other guarded paths, so it is
					// guarded differently. The DELETE really did happen, so the
					// success still has to reach the host or the deleted card
					// lingers on the board until the next load; what must not
					// happen is the host acting on whatever id is on screen when
					// it lands. Hence the id is captured here, next to the
					// sequence, and the hosts only close the drawer when the id
					// they are told about is the one they still have open.
					// The failure has nothing to report about the record on
					// screen, so it takes the ordinary sequence guard.
					var seq = reqSeqRef.current;
					var deletedId = props.id;
					var onDeleted = props.onDeleted;
					api( 'applications/' + deletedId, { method: 'DELETE' } )
						.then( function () {
							if ( onDeleted ) { onDeleted( deletedId ); }
						} )
						.catch( function ( err ) {
							if ( ! isCurrentRequest( seq ) ) { return; }
							setActionErr( ( err && err.message ) || __( 'The application could not be deleted.', 'vakanssi' ) );
						} );
				},
			} );
		}

		// wp.components.Modal takes `headerActions` on every WordPress this plugin
		// supports (6.6 and later; WordPress 6.4's Modal had no such prop). A Modal
		// without it drops the prop with no trace. A navigation control cannot
		// afford that. So render into the header,
		// then check whether it actually landed, and fall back to a row above the
		// body if not.
		var navSlotRef = useRef( null );
		// Whether THIS render produced a stepper (set where navRow is built below).
		var navRenderedRef = useRef( false );
		var navInHeaderState = useState( true );
		var navInHeader = navInHeaderState[ 0 ];
		var setNavInHeader = navInHeaderState[ 1 ];
		useLayoutEffect( function () {
			// Judge only a render that produced a stepper. A drawer opened on a
			// candidate with no sequence (alone in their column) renders none, and
			// reading that as "the header dropped it" moved the stepper into the
			// body for good: the first move out of the column then inserted a row
			// above the panes and pushed them down, and moving back pulled them up
			// again. A stepper that WAS rendered but did not mount in the header
			// (a Modal without headerActions) still falls back to the body row.
			if ( ! navInHeader || ! navRenderedRef.current ) { return; }
			var landed = navSlotRef.current && navSlotRef.current.closest
				&& navSlotRef.current.closest( '.components-modal__header' );
			if ( ! landed ) { setNavInHeader( false ); }
		} );

		// Fresh closures every render, so the document listener reads them through a
		// ref instead of resubscribing on each one.
		var navRef = useRef( {} );
		navRef.current = {
			onPrev: props.onPrev,
			onNext: props.onNext,
			requestLeave: requestLeave,
			confirmOpen: !! confirmPending,
		};

		useEffect( function () {
			function onDocKeyDown( e ) {
				if ( e.defaultPrevented || e.altKey || e.ctrlKey || e.metaKey || e.shiftKey ) { return; }
				if ( 'ArrowLeft' !== e.key && 'ArrowRight' !== e.key ) { return; }

				// Text entry and the widgets that own the arrows keep them. The tab
				// strip binds them itself as a standard tablist, so guard on the
				// element rather than on listener order.
				var t = e.target;
				if ( t && t.closest && t.closest( 'input, textarea, select, [contenteditable=""], [contenteditable="true"], [role="tablist"], [role="listbox"], [role="slider"]' ) ) { return; }

				// A stacked dialog owns the keyboard. Counting overlays catches our
				// own confirm, the move-email confirm (owned by the HOST, so this
				// component cannot see its state) and any modal a panel opens.
				if ( navRef.current.confirmOpen ) { return; }
				if ( document.querySelectorAll( '.components-modal__screen-overlay' ).length > 1 ) { return; }

				var forward = ( 'ArrowRight' === e.key ) !== isRtlAdmin();
				var go = forward ? navRef.current.onNext : navRef.current.onPrev;
				if ( ! go ) { return; }
				e.preventDefault();
				navRef.current.requestLeave( go );
			}
			document.addEventListener( 'keydown', onDocKeyDown );
			return function () { document.removeEventListener( 'keydown', onDocKeyDown ); };
		}, [] );

		// Announce the arrival. A Modal title changing while the dialog is already
		// open is not reliably announced, and the visible "3 of 27" must NOT also be
		// a live region or it announces twice. Skipped on the first open, which the
		// dialog itself announces.
		//
		// Every step after the first open owes one announcement, made when that
		// candidate's own data arrives. On the render where props.id changes,
		// `data` still holds the application just left (the reset that clears
		// it runs in this same commit), and announcing then spoke the previous
		// candidate's name with the new position (docs audit #55). A step whose
		// data never arrived still leaves the next one owing, so stepping back
		// to where you were is announced too.
		var openedRef = useRef( false );
		var owedRef = useRef( false );
		useEffect( function () {
			if ( openedRef.current ) {
				owedRef.current = true;
			}
			openedRef.current = true;
		}, [ props.id ] );
		useEffect( function () {
			if ( ! owedRef.current ) { return; }
			if ( ! data || ! data.application || Number( data.application.id ) !== Number( props.id ) ) { return; }
			owedRef.current = false;
			if ( ! wp.a11y || ! wp.a11y.speak ) { return; }
			var name = data.application.candidate_name || __( 'Candidate', 'vakanssi' );
			wp.a11y.speak(
				( props.navPosition && undefined !== props.navPosition.index )
					? sprintf( /* translators: 1: candidate name, 2: position, 3: total. */ __( '%1$s, %2$d of %3$d', 'vakanssi' ), name, props.navPosition.index, props.navPosition.total )
					: name,
				'polite'
			);
		} );

		if ( ! Modal ) {
			return null;
		}

		// Extra content for the modal's header, after the stepper.
		var headerAside = null;

		var body;
		if ( null === data ) {
			body = el( Spinner, null );
		} else if ( false === data ) {
			body = el( 'div', { className: 'vakanssi-drawer-loaderror' },
				el( 'p', null, __( 'Could not load this candidate.', 'vakanssi' ) ),
				el( Button, { variant: 'secondary', isSmall: true, onClick: load }, __( 'Try again', 'vakanssi' ) )
			);
		} else {
			// Printed as the server formatted it: in the site's time zone and
			// date format, like the printed sheet. Never formatted here, where
			// only the browser's zone is known.
			var appliedDate = data.application.created_at_display || '—';
			// Extension slot output computed once: also drives the --single grid
			// modifier below when no module has anything to add to the right
			// column.
			var extData = filterData();
			var panels = drawerPanels( extData, { reload: load, setDirty: setPanelDirty } );
			var railExtra = railSections( extData, { reload: load } );
			// Header controls (glanceable application state) go in the header
			// state strip; details sections go in the Details tab, so the
			// identity rail stays a compact card and never needs to scroll.
			var headerExtra = headerControls( extData, { reload: load } );
			var detailsExtra = detailsSections( extData, { reload: load } );
			// Slimmed header line: job title, status and rating now live in the
			// identity rail, so the subtitle only carries the "when / where".
			var subtitle = sprintf(
				/* translators: 1: applied date, 2: source. */
				__( 'Applied %1$s · via %2$s', 'vakanssi' ),
				appliedDate,
				sourceHeaderName( data.application ) || '—'
			);

			var pctx = data.related_summary || {};
			var pTotal = pctx.total || 1;
			var pCandidateId = ( data.candidate && data.candidate.id ) || data.application.candidate_id || 0;
			var pBits = [];
			if ( pTotal > 1 ) {
				pBits.push( sprintf( /* translators: %d: total applications by this person. */ __( '%d applications', 'vakanssi' ), pTotal ) );
				if ( pctx.jobs_count > 1 ) {
					pBits.push( sprintf( /* translators: %d: distinct jobs applied to. */ __( '%d jobs', 'vakanssi' ), pctx.jobs_count ) );
				}
				if ( pctx.first_applied_display ) {
					pBits.push( sprintf( /* translators: %s: month and year first applied. */ __( 'first applied %s', 'vakanssi' ), pctx.first_applied_display ) );
				}
			}

			// ---- Identity rail: an always-populated candidate card. Because it
			// is an identity card rather than a stack of maybe-present blocks, the
			// left side can never collapse to a couple of stray lines. ----
			var mono = data.application.monogram;
			var railEmail = ( data.candidate && data.candidate.email ) || data.application.email || '';
			var railPhone = ( data.candidate && data.candidate.phone ) || '';
			var railLinked = ( data.meta && 'string' === typeof data.meta.linkedin_url && /^https?:\/\//.test( data.meta.linkedin_url ) ) ? data.meta.linkedin_url : '';
			var elig = data.location_eligibility || {};
			var hasCountry = 'eligible' === elig.status || 'ineligible' === elig.status;

			var rail = el( 'div', { className: 'vakanssi-drawer-rail' },
				el( 'div', { className: 'vakanssi-rail-head' },
					( mono && mono.initials )
						? el( 'span', { className: 'vakanssi-drawer-avatar', 'aria-hidden': 'true', style: { backgroundColor: mono.bg, color: mono.fg } }, mono.initials )
						: null,
					el( 'div', { className: 'vakanssi-rail-headtext' },
						el( 'div', { className: 'vakanssi-rail-name' }, data.application.candidate_name || __( 'Candidate', 'vakanssi' ) ),
						jobLabel( data.application ) ? el( 'div', { className: 'vakanssi-rail-role' },
							data.application.job_url
								? el( 'a', { href: data.application.job_url, onClick: leaveByLink }, jobLabel( data.application ) )
								: jobLabel( data.application )
						) : null
					)
				),
				el( 'div', { className: 'vakanssi-rail-badges' },
					el( 'span', { className: 'vakanssi-rail-status vakanssi-status--' + data.application.status }, statusLabel( data.application.status ) ),
					ratingWidget(),
					settings.canEdit
						? ( 'withdrawn' === data.application.status
							? el( Button, { variant: 'link', isSmall: true, className: 'vakanssi-rail-statusaction', onClick: function () { setStatus( 'reopen' ); } }, __( 'Reopen', 'vakanssi' ) )
							: el( Button, { variant: 'link', isSmall: true, className: 'vakanssi-rail-statusaction', onClick: function () { setStatus( 'withdraw' ); } }, __( 'Mark withdrawn', 'vakanssi' ) ) )
						: null
				),
				actionErr ? el( 'p', { className: 'vakanssi-rail-error', role: 'alert' }, actionErr ) : null,
				el( 'ul', { className: 'vakanssi-rail-contact' },
					el( 'li', null, railIcon( ICON_MAIL ), railEmail
						? el( 'a', { href: 'mailto:' + railEmail }, railEmail )
						: el( 'span', { className: 'vakanssi-rail-muted' }, __( 'No email on file', 'vakanssi' ) ) ),
					railPhone ? el( 'li', null, railIcon( ICON_PHONE ), el( 'a', { href: 'tel:' + railPhone.replace( /[^+\d]/g, '' ), dir: 'ltr' }, railPhone ) ) : null,
					railLinked ? el( 'li', null, railIcon( ICON_LINK ), el( 'a', { href: railLinked, target: '_blank', rel: 'noopener noreferrer' }, __( 'LinkedIn profile', 'vakanssi' ) ) ) : null,
					hasCountry ? el( 'li', null, railIcon( ICON_PIN ), el( 'span', null, elig.country_name,
						'ineligible' === elig.status ? el( 'span', { className: 'vakanssi-rail-flag' }, ' · ' + __( 'outside eligible countries', 'vakanssi' ) ) : null ) ) : null,
					// Details typed in with this application that differ from the
					// person's stored ones, which a re-apply never replaces. The
					// server words it; React renders it as text.
					( 'string' === typeof data.details_note && data.details_note )
						? el( 'li', { className: 'vakanssi-rail-details-note' }, railIcon( ICON_INFO ), el( 'span', { className: 'vakanssi-rail-muted' }, data.details_note ) )
						: null
				),
				// Applied date + source live in the header subtitle ("Applied … ·
				// via …"), so the rail doesn't repeat them — keeping it a compact,
				// scroll-free identity card.
				railExtra.map( function ( s, i ) {
					return el( 'div', { key: s.id || ( 'rail-' + i ), className: 'vakanssi-rail-section' }, s.node );
				} ),
				null
			);

			// ---- Overview tab: cover letter, files (with PDF preview) and the
			// candidate-history bridge. Each sub-block shows an empty-state card
			// when it has no data, instead of vanishing. In edit mode the whole
			// tab becomes the contact edit form. ----
			var canEditFiles = !! settings.canEdit;

			// Upload control (staff with edit rights): a labelled file input,
			// shown whether or not a CV is already on file. The accept hint only
			// filters the dialog — ProtectedStorage validates server-side.
			var uploadControl = canEditFiles
				? el( 'div', { className: 'vakanssi-ov-upload' },
					el( 'label', { className: 'vakanssi-ov-upload-btn' },
						fileBusy ? el( Spinner, null ) : null,
						( data.files && data.files.length ) ? __( 'Add file', 'vakanssi' ) : __( 'Upload CV', 'vakanssi' ),
						el( 'input', {
							type: 'file',
							accept: settings.cvAccept || '',
							disabled: fileBusy,
							onChange: uploadFile,
							className: 'screen-reader-text',
						} )
					),
					settings.cvMaxMb
						? el( 'span', { className: 'vakanssi-ov-upload-hint' }, sprintf( /* translators: %d: max file size in MB. */ __( 'PDF or Word, up to %d MB.', 'vakanssi' ), settings.cvMaxMb ) )
						: null,
					fileErr ? el( 'span', { className: 'vakanssi-edit-error', role: 'alert' }, fileErr ) : null
				)
				: null;

			var filesNode = ( data.files && data.files.length )
				? el( Fragment, null,
					el( 'ul', { className: 'vakanssi-ov-files' },
						data.files.map( function ( f ) {
							// Files arrive newest-first. When there is more than one — a
							// candidate re-applied to correct their attachment — the newest
							// is the one the recruiter should read, so it is labelled and
							// the rest are visibly demoted. Two identical-looking rows would
							// just move the "reviewed the wrong CV" problem, not fix it.
							var multiple = data.files.length > 1;
							return el( 'li', {
								key: f.id,
								className: 'vakanssi-ov-file' + ( multiple && ! f.is_latest ? ' is-superseded' : '' ),
							},
								el( 'a', { href: f.download_url, className: 'vakanssi-ov-file-name' }, f.filename ),
								multiple && f.is_latest
									? el( 'span', { className: 'vakanssi-ov-file-badge' }, __( 'Latest', 'vakanssi' ) )
									: null,
								( multiple && f.uploaded_at )
									? el( 'span', { className: 'vakanssi-ov-file-date' }, f.uploaded_at )
									: null,
								'application/pdf' === f.mime
									? el( Button, { variant: 'link', isSmall: true, onClick: function () { togglePreview( f.id ); } }, previews[ f.id ] ? __( 'Hide preview', 'vakanssi' ) : __( 'Preview', 'vakanssi' ) )
									: null,
								canEditFiles
									? el( Button, { variant: 'link', isSmall: true, isDestructive: true, disabled: fileBusy, onClick: function () { removeFile( f.id, f.filename ); } }, __( 'Remove', 'vakanssi' ) )
									: null
							);
						} )
					),
					data.files.map( function ( f ) {
						return 'application/pdf' === f.mime && previews[ f.id ]
							? el( 'iframe', {
								key: 'preview-' + f.id,
								src: f.download_url + '&disposition=inline',
								className: 'vakanssi-cv-preview',
								title: f.filename,
							} )
							: null;
					} ),
					uploadControl
				)
				: el( Fragment, null,
					emptyState(
						__( 'No CV on file', 'vakanssi' ),
						canEditFiles ? __( 'Upload one below, or the candidate can attach it when they apply.', 'vakanssi' ) : __( 'This candidate applied without an attachment.', 'vakanssi' )
					),
					uploadControl
				);

			var hasHistory = data.related && data.related.length;
			var historyHeading = ( hasHistory && data.related_summary )
				? ( 1 === data.related_summary.count
					? __( '1 other application', 'vakanssi' )
					: sprintf( /* translators: %d: number of other applications by this person. */ __( '%d other applications', 'vakanssi' ), data.related_summary.count ) )
				: __( 'Candidate history', 'vakanssi' );
			var historyNode = hasHistory
				? el( 'ul', { className: 'vakanssi-history-list' },
					data.related.map( function ( r ) {
						var sameJob = r.job_id === data.application.job_id;
						return el( 'li', { key: r.id, className: 'vakanssi-history-item' },
							el( 'button', {
								type: 'button',
								className: 'vakanssi-history-link',
								// Through requestLeave: this abandons the application on
								// screen exactly as closing does, and used to do it with
								// no prompt and no reset.
								onClick: function () {
									requestLeave( function () {
										if ( props.onOpenRelated ) { props.onOpenRelated( r.id ); }
									} );
								},
							},
								el( 'span', { className: 'vakanssi-history-job' },
									jobLabel( r ) || __( '(unspecified)', 'vakanssi' ),
									sameJob ? el( 'span', { className: 'vakanssi-history-tag' }, __( 'This job', 'vakanssi' ) ) : null
								),
								el( 'span', { className: 'vakanssi-history-metaline' },
									r.stage_name ? r.stage_name + ' · ' : '',
									el( 'span', { className: 'vakanssi-status vakanssi-status--' + r.status }, statusLabel( r.status ) )
								)
							)
						);
					} )
				)
				: emptyState( __( 'First application', 'vakanssi' ), __( 'No other applications from this person yet.', 'vakanssi' ) );

			var overviewNode = form
				? el( EditForm, {
					id: props.id,
					form: form,
					original: original,
					detailsVersion: data.details_version,
					// EditForm is a sibling, not a child of the request
					// sequence, so it is handed the two halves of the idiom
					// rather than the ref: capture at request time, check on
					// arrival. Both read `reqSeqRef`, which is stable across
					// renders, so even a closure from a render the drawer has
					// long left sees the live value.
					currentSeq: function () { return reqSeqRef.current; },
					isCurrentRequest: isCurrentRequest,
					onChange: function ( key, value ) {
						var next = {};
						Object.keys( form ).forEach( function ( k ) { next[ k ] = form[ k ]; } );
						next[ key ] = value;
						setForm( next );
					},
					onCancel: function () {
						if ( isDirty() ) {
							requestConfirm( setConfirmPending, {
								message: __( 'Discard unsaved changes?', 'vakanssi' ),
								confirmLabel: __( 'Discard', 'vakanssi' ),
								cancelLabel: __( 'Keep editing', 'vakanssi' ),
								isDestructive: true,
								onConfirm: exitEdit,
							} );
							return;
						}
						exitEdit();
					},
					onSaved: function ( payload ) {
						exitEdit();
						if ( payload && payload.application ) {
							takeRating( props.ratingHost, props.id, { source: 'row', rating: payload.application.rating, at: payload.application.updated_at } );
						}
						setData( payload );
						if ( props.onEdited ) {
							props.onEdited( payload );
						}
					},
					// The conflict banner's "Discard mine and load theirs": the
					// 409 already carried the teammate's fresh values (`current`,
					// the same shape a GET returns) — adopt them and leave edit
					// mode, same confirm-then-discard shape as Cancel above, just
					// a distinct message for this specific "whose edits" framing.
					onDiscardConflict: function ( current ) {
						requestConfirm( setConfirmPending, {
							message: __( 'Discard your unsaved changes?', 'vakanssi' ),
							confirmLabel: __( 'Discard', 'vakanssi' ),
							cancelLabel: __( 'Keep editing', 'vakanssi' ),
							isDestructive: true,
							onConfirm: function () {
								// A conflict is only ever raised for an application
								// that still exists, so the server-side re-GET
								// (AbstractController::conflict_response()) should
								// always have succeeded — `current` null is the
								// belt-and-suspenders case where even THAT failed;
								// fall back to a real reload rather than setting
								// data to null (which would strand the drawer on
								// its spinner with no request in flight to resolve it).
								if ( current ) {
									if ( current.application ) {
										takeRating( props.ratingHost, props.id, { source: 'row', rating: current.application.rating, at: current.application.updated_at } );
									}
									setData( current );
									// The card or row shows the same teammate's
									// values, by the host's version rules.
									if ( props.onEdited ) {
										props.onEdited( current );
									}
								} else {
									load();
								}
								exitEdit();
							},
						} );
					},
				} )
				: el( Fragment, null,
					el( 'section', { className: 'vakanssi-ov-section' },
						el( 'h3', null, __( 'Cover letter', 'vakanssi' ) ),
						( data.meta && data.meta.cover_letter )
							? el( 'p', { className: 'vakanssi-ov-cover' }, data.meta.cover_letter )
							: emptyState( __( 'No cover letter', 'vakanssi' ), __( 'This candidate applied without one.', 'vakanssi' ) )
					),
					el( 'section', { className: 'vakanssi-ov-section' },
						el( 'h3', null, __( 'Files', 'vakanssi' ) ),
						filesNode
					),
					el( 'section', { className: 'vakanssi-ov-section' },
						el( 'h3', null, historyHeading ),
						historyNode
					)
				);

			// ---- Activity tab: the merged audit + email timeline, or an empty
			// state when there is genuinely nothing logged. ----
			// "Send email" affordance + inline composer (editors, candidate has an
			// email, and the Email module is actually on). Without that last
			// clause the composer was offered on a site that cannot send:
			// writing a message and pressing Send returned a failure blaming the
			// mail settings, which were not the problem. The server refuses it
			// either way; this is what stops it being offered.
			//
			// An ABSENT flag reads as on: it means this script is newer than
			// the PHP that localized it (a cached page mid-upgrade), and hiding
			// a working composer because of that would be a worse regression
			// than briefly offering one on a site that has mail switched off,
			// where the server still refuses. A PRESENT flag arrives as "1" or
			// "" (see localizedFlag()).
			var canMessage = settings.canEdit && localizedFlag( settings.canEmail, true )
				&& ( ( data.candidate && data.candidate.email ) || data.application.email );
			var composeNode = canMessage
				? ( compose
					? el( 'div', { className: 'vakanssi-compose' },
						el( 'input', {
							type: 'text', className: 'vakanssi-compose-subject',
							placeholder: __( 'Subject', 'vakanssi' ),
							'aria-label': __( 'Email subject', 'vakanssi' ),
							value: compose.subject,
							onChange: function ( e ) { setCompose( { subject: e.target.value, body: compose.body } ); },
						} ),
						el( 'textarea', {
							className: 'vakanssi-compose-body', rows: 5,
							placeholder: __( 'Write a message to the candidate…', 'vakanssi' ),
							'aria-label': __( 'Message to the candidate', 'vakanssi' ),
							value: compose.body,
							onChange: function ( e ) { setCompose( { subject: compose.subject, body: e.target.value } ); },
						} ),
						el( 'div', { className: 'vakanssi-compose-actions' },
							el( Button, { variant: 'primary', isSmall: true, isBusy: sending, disabled: sending, onClick: sendCustomEmail }, __( 'Send message', 'vakanssi' ) ),
							el( Button, { variant: 'tertiary', isSmall: true, onClick: function () { setCompose( null ); } }, __( 'Cancel', 'vakanssi' ) )
						)
					)
					: el( 'div', { className: 'vakanssi-compose-open' },
						el( Button, { variant: 'secondary', isSmall: true, onClick: function () { setCompose( { subject: '', body: '' } ); } }, __( 'Send email', 'vakanssi' ) )
					)
				)
				: null;

			var timelineNode = ( data.timeline && data.timeline.length )
				? el( 'div', { className: 'vakanssi-drawer-timeline' },
					data.timeline.map( function ( t, i ) {
						var isEmail = 'email' === t.kind;
						return el( 'div', { key: 'tl-' + i, className: 'vakanssi-timeline-item' + ( isEmail ? ' vakanssi-timeline-item--email' : '' ) },
							el( 'div', { className: 'vakanssi-timeline-main' },
								el( 'span', { className: 'vakanssi-timeline-label' }, t.label + ( t.actor ? ' · ' + t.actor : '' ) ),
								// Show what was actually sent, and offer a resend for emails.
								// Only where the server says the message can actually be
								// rebuilt (t.resendable): the email log stores a subject but
								// never a body, so ad-hoc messages and interview invites
								// have nothing to rebuild from and the button
								// only ever produced a 409. Those keep their own resend action
								// in the Interviews panel.
								( isEmail && t.subject ) ? el( 'span', { className: 'vakanssi-timeline-subject' }, '“' + t.subject + '”' ) : null,
								// `canEmail` as well as the row's own `resendable`:
								// the server already answers false for every row
								// while the module is off, but a payload cached
								// from before it was switched off would still
								// carry true, and offering a button that can only
								// fail is what this pair exists to stop. Same
								// absent-means-on reading as the composer above.
								( isEmail && t.resendable && settings.canEdit && localizedFlag( settings.canEmail, true ) )
									? el( Button, { variant: 'link', isSmall: true, className: 'vakanssi-timeline-resend', onClick: function () { resendEmail( t.id, t.resend_to ); } }, __( 'Resend', 'vakanssi' ) )
									: null
							),
							el( 'span', { className: 'vakanssi-timeline-date' }, t.date ) );
					} ) )
				: emptyState( __( 'No activity yet', 'vakanssi' ), __( 'Stage changes and emails will appear here.', 'vakanssi' ) );

			var activityNode = el( Fragment, null, composeNode, timelineNode );

			// Workspace tabs: Overview + Activity are always present; modules
			// (Notes, Interviews) append their own.
			// ---- Details tab: person-level metadata (whatever sections
			// modules contribute). Added to the strip only when a module
			// contributes a section, so without one the identity rail stays a
			// compact, scroll-free card. ----
			var detailsNode = detailsExtra.length
				? el( Fragment, null,
					detailsExtra.map( function ( s, i ) {
						return el( 'section', { key: s.id || ( 'det-' + i ), className: 'vakanssi-ov-section vakanssi-details-section' }, s.node );
					} )
				)
				: null;

			// Workspace tabs: who the candidate is, then the work, then the record.
			// Overview and Activity are always present; Details (when
			// populated) follows Overview; the module panels (Notes, Interviews)
			// land between, in module-registration order.
			//
			// Activity is deliberately LAST. It is a read-only audit trail of stage
			// moves and sent email, consulted occasionally, while Notes is the tab
			// the team works in every day. Sitting third it pushed the daily surface
			// behind a log. Nothing addresses a tab by index (Tabs takes
			// `initial: 0`), so moving it reorders nothing else.
			var tabs = [ { id: 'overview', title: __( 'Overview', 'vakanssi' ), content: overviewNode } ];
			if ( detailsNode ) {
				tabs.push( { id: 'details', title: __( 'Details', 'vakanssi' ), content: detailsNode } );
			}
			tabs = tabs.concat( panels.map( function ( p ) {
				return { id: p.id, title: p.title, count: p.count, content: p.node };
			} ) );
			tabs.push( { id: 'activity', title: __( 'Activity', 'vakanssi' ), count: ( data.timeline && data.timeline.length ) || null, content: activityNode } );

			body = el(
				Fragment,
				null,
				el( 'div', { className: 'vakanssi-drawer-header' },
					el( 'div', { className: 'vakanssi-drawer-headmain' },
						pTotal > 1
							? el( 'div', { className: 'vakanssi-drawer-personline' },
								el( 'span', null, pBits.join( ' \u00b7 ' ) ),
								( pCandidateId && settings.candidatesUrl )
									? el( 'a', { className: 'vakanssi-person-seeall', href: settings.candidatesUrl + '&view=list&candidate=' + pCandidateId, onClick: leaveByLink }, sprintf( /* translators: %d: total applications by this person. */ __( 'See all %d \u2192', 'vakanssi' ), pTotal ) )
									: null )
							: null,
						el( 'div', { className: 'vakanssi-drawer-subtitle' },
							pTotal > 1 ? el( 'span', { className: 'vakanssi-thisapp-label' }, __( 'This application: ', 'vakanssi' ) ) : null,
							subtitle ) ),
					el( 'div', { className: 'vakanssi-drawer-actionsrow' },
						// Header controls sit on the left, always glanceable; the
						// record actions stay right-aligned.
						headerExtra.length
							? el( 'div', { className: 'vakanssi-drawer-headctl' },
								headerExtra.map( function ( c, i ) {
									return el( 'div', { key: c.id || ( 'hc-' + i ), className: 'vakanssi-header-control' }, c.node );
								} ) )
							: null,
						settings.canEdit && ! form
							? el( Button, { variant: 'secondary', isSmall: true, onClick: startEdit }, __( 'Edit details', 'vakanssi' ) )
							: null,
						data.print_url
							? el( Button, {
								variant: 'secondary',
								isSmall: true,
								href: data.print_url,
								target: '_blank',
							}, __( 'Print / PDF', 'vakanssi' ) )
							: null,
						( settings.canDelete && ! form )
							? el( Button, {
								variant: 'secondary',
								isSmall: true,
								isDestructive: true,
								className: 'vakanssi-drawer-delete',
								onClick: deleteApplication,
							}, __( 'Delete', 'vakanssi' ) )
							: null
					)
				),
				data.related_summary && data.related_summary.has_reapplied
					? el( 'div', { className: 'vakanssi-drawer-reapplied', role: 'note' },
						el( 'span', { className: 'vakanssi-reapplied-icon', 'aria-hidden': 'true' }, '⚠' ),
						el( 'span', null, __( 'This person applied to this job before; see their history in Overview.', 'vakanssi' ) )
					)
					: null,
				settings.canMove
					? el(
						'div',
						{ className: 'vakanssi-drawer-stagebar' },
						el( 'strong', null, __( 'Move to: ', 'vakanssi' ) ),
						props.stages.map( function ( s ) {
							// One value is both what the bar shows as current AND the
							// move's CAS precondition below: data.application.stage_id.
							// It is kept current by every server answer for this app:
							// the drawer's own GETs/saves write it directly, and the
							// host pushes confirmed moves and conflicts in through
							// props.knownStage (effect above). Before, the bar showed
							// props.movedStageId while the move sent the stage the
							// drawer was OPENED on, so a single user's second move
							// 409ed as "a teammate moved them".
							var drawerStageId = data.application.stage_id;
							var isCurrent = s.id === drawerStageId;
							return el(
								Button,
								{
									key: s.id,
									variant: isCurrent ? 'primary' : 'secondary',
									isSmall: true,
									// Also disabled while a move of THIS app is in flight: a
									// second click before the first answer would send the
									// pre-move stage as its precondition and 409 against
									// the user's own first move.
									disabled: isCurrent || !! props.moveInFlight,
									'aria-pressed': isCurrent,
									style: { marginInlineEnd: '6px', marginBlockStart: '6px' },
									// Keep the drawer OPEN on move — the Board reflects the new
									// stage above + shows the confirmation below.
									// 3rd arg: the drawer's OWN last-known stage id (its payload,
									// or the stage it just moved to) — not the host's local
									// card-array lookup — so the CAS precondition reflects what
									// THIS drawer actually last saw (the host may not have this
									// exact card hydrated, e.g. reached via a deep link). A live
									// mismatch still just 409s; the server is the actual
									// authority either way.
									//
									// The List host closes the drawer on a move, so there the
									// move abandons the application exactly as closing does and
									// goes through the same guard. The Board stays open, so a
									// move there loses nothing and is never interrupted.
									onClick: function () {
										var targetId = props.id;
										var drawerStatus = data.application.status;
										function doMove() { props.onMove( targetId, s.id, drawerStageId, drawerStatus ); }
										if ( props.closesOnMove ) {
											requestLeave( doMove );
										} else {
											doMove();
										}
									},
								},
								s.name
							);
						} )
					)
					: null,
				// A stale-move conflict (409) on THIS application: set by the host
				// (Board/ListDrawerHost) from handleMoveConflict() when the drawer
				// happened to be open on the app a move just failed for. Sits right
				// under the stage bar, which is what it's explaining.
				props.drawerConflict
					? el( shared.ui.Banner, { tone: 'warning', role: 'alert', actions: props.drawerConflict.actions }, props.drawerConflict.message )
					: null,
				el( 'div', { className: 'vakanssi-drawer-layout' },
					rail,
					// Keying on the edit mode forces the tab set back to Overview
					// (where the edit form lives) when editing starts, and restores
					// a fresh workspace when it ends.
					el( Tabs, {
						key: form ? 'edit' : 'view',
						tabs: tabs,
						// Editing lives in Overview, so the edit remount must land
						// there. Otherwise resume the tab this operator was last in,
						// falling back to Overview when this candidate has no such tab
						// (module off, or no Details sections).
						initial: form ? 0 : tabIndexById( tabs, lastTabId ),
						onActiveChange: form ? null : setLastTabId,
					} )
				)
			);
		}

		/**
		 * A step button. Deliberately never `disabled`: disabling the focused
		 * button blurs it to <body>, which is exactly what would happen the moment
		 * you press Next onto the last candidate. aria-disabled plus an early
		 * return keeps focus without Button's focusable-disabled prop, which
		 * WordPress 6.6 names `__experimentalIsFocusable` and later releases
		 * `accessibleWhenDisabled`.
		 *
		 * @param {string}   key   React key and modifier class.
		 * @param {Function} go    Host thunk, or null at the end of the sequence.
		 * @param {string}   label Accessible name.
		 * @return {Object} Element.
		 */
		function navButton( key, go, label ) {
			return el( Button, {
				key: key,
				className: 'vakanssi-drawer-nav-btn is-' + key + ( go ? '' : ' is-disabled' ),
				'aria-disabled': go ? undefined : 'true',
				'aria-label': label,
				onClick: function () {
					if ( ! go ) { return; }
					requestLeave( go );
				},
			}, el( 'span', { className: 'vakanssi-drawer-nav-chev', 'aria-hidden': 'true' }, 'prev' === key ? '\u2039' : '\u203a' ) );
		}

		/**
		 * Accessible name for a step button, naming the destination when we know
		 * it. Paging a queue with a screen reader is far more tolerable when the
		 * button says who is next, and both hosts have the name already.
		 *
		 * @param {boolean} isNext Whether this is the forward button.
		 * @param {string}  name   Destination candidate name, '' when unknown.
		 * @return {string} Accessible label.
		 */
		function navLabel( isNext, name ) {
			if ( ! name ) {
				return isNext ? __( 'Next candidate', 'vakanssi' ) : __( 'Previous candidate', 'vakanssi' );
			}
			if ( isNext ) {
				/* translators: %s: candidate name. */
				return sprintf( __( 'Next candidate: %s', 'vakanssi' ), name );
			}
			/* translators: %s: candidate name. */
			return sprintf( __( 'Previous candidate: %s', 'vakanssi' ), name );
		}

		/**
		 * Accessible name for the whole control group.
		 *
		 * @param {Object|null} pos Position descriptor.
		 * @return {string} Group label.
		 */
		function navGroupLabel( pos ) {
			if ( ! pos || pos.pending ) {
				return __( 'Candidate navigation', 'vakanssi' );
			}
			if ( undefined !== pos.left ) {
				return sprintf(
					/* translators: 1: stage name, 2: number of candidates still in that stage. */
					_n( 'Moved out of %1$s. %2$d candidate left there.', 'Moved out of %1$s. %2$d candidates left there.', pos.left, 'vakanssi' ),
					pos.stage,
					pos.left
				);
			}
			if ( pos.stage ) {
				/* translators: 1: position in the column, 2: column total, 3: stage name. */
				return sprintf( __( 'Candidate %1$d of %2$d in %3$s', 'vakanssi' ), pos.index, pos.total, pos.stage );
			}
			/* translators: 1: position on the page, 2: rows on the page. */
			return sprintf( __( 'Candidate %1$d of %2$d listed on this page', 'vakanssi' ), pos.index, pos.total );
		}

		/**
		 * The visible counter: "2 of 3" while the candidate is in the column the
		 * arrows walk, or "2 left in New" once they have moved out of it. Empty
		 * while their move is waiting for the server (`pending`): the span still
		 * renders at its minimum width, so the arrows do not close up.
		 *
		 * @param {Object} pos Position descriptor.
		 * @return {string} Counter text.
		 */
		function navPositionText( pos ) {
			if ( pos.pending ) {
				return '';
			}
			if ( undefined !== pos.left ) {
				if ( ! pos.left ) {
					/* translators: %s: stage name. */
					return sprintf( __( 'None left in %s', 'vakanssi' ), pos.stage );
				}
				/* translators: 1: stage name, 2: number of candidates still in that stage. Shown between the previous/next arrows, so avoid wording that reads as a direction. */
				return sprintf( _n( '%2$d left in %1$s', '%2$d left in %1$s', pos.left, 'vakanssi' ), pos.stage, pos.left );
			}
			/* translators: 1: position in the sequence, 2: total. */
			return sprintf( __( '%1$d of %2$d', 'vakanssi' ), pos.index, pos.total );
		}

		// Hidden entirely when there is no sequence (a deep-linked application the
		// board never loaded, a list with no rows to walk). Its presence means "you
		// are in a sequence"; a dimmed arrow means "you are at its edge".
		var navRow = ( props.onPrev || props.onNext || props.navPosition )
			? el( 'div', {
				className: 'vakanssi-drawer-nav' + ( navInHeader ? ' is-in-header' : '' ),
				role: 'group',
				ref: navSlotRef,
				'aria-label': navGroupLabel( props.navPosition ),
			},
				navButton( 'prev', props.onPrev, navLabel( false, props.navPrevName ) ),
				props.navPosition
					? el( 'span', { className: 'vakanssi-drawer-nav-pos' }, navPositionText( props.navPosition ) )
					: null,
				navButton( 'next', props.onNext, navLabel( true, props.navNextName ) )
			)
			: null;
		navRenderedRef.current = !! navRow;

		return el(
			Modal,
			{
				title: ( data && data.application && data.application.candidate_name ) || props.title || __( 'Candidate', 'vakanssi' ),
				className: 'vakanssi-drawer-modal',
				onRequestClose: requestClose,
				// Both live in the modal's own header, which is NOT part of `body`.
				// That matters: `body` is replaced wholesale by a Spinner while the
				// next candidate loads, so a control rendered inside it unmounts on
				// every step and takes keyboard focus to <body> with it. Up here it
				// survives, which is what lets an operator hold Next.
				//
				// Order is deliberate: the stepper sits before any extra header
				// content, which then puts distance between a rapid-fire Next and
				// the close button.
				headerActions: ( navInHeader && navRow )
					? el( Fragment, null, navRow, headerAside )
					: headerAside,
			},
			// Fallback row, only when the header did not take it: see navInHeader above.
			navInHeader ? null : navRow,
			body,
			confirmDialog( confirmPending, function () { setConfirmPending( null ); } ),
			// A modal the host opens over this drawer (the stage-move "Email the
			// candidate?" confirm). It has to be rendered INSIDE this Modal:
			// @wordpress/components' Modal closes every other open Modal at its
			// own level when it mounts, so the same confirm rendered as the
			// drawer's sibling dismissed the drawer the moment it opened.
			// Nested modals are tracked separately and leave this one open.
			props.hostModal || null
		);
	}

	/**
	 * Human "time ago" for an application: 'today' within a day, '%dd ago' up
	 * to 30 days, then its date as the server formatted it (site time zone and
	 * date format, in the admin's language). The age is elapsed time, so the
	 * browser's zone does not change it; a calendar date would, which is why
	 * the date itself is never formatted here.
	 *
	 * @param {Object} app Application row: `created_at` (UTC) and `created_at_display`.
	 * @return {string} Formatted string, or '' when unparsable.
	 */
	function timeAgo( app ) {
		var d = new Date( String( app.created_at ).replace( ' ', 'T' ) + 'Z' );
		if ( isNaN( d.getTime() ) ) { return ''; }
		// Calendar days in the site's time zone: the day the server says the
		// application arrived (`created_day`) against today there, from the
		// site's current UTC offset (PipelinePage). Counting whole 24-hour
		// periods called an application from 23:30 yesterday "today" until
		// 23:30 today. Without both values, elapsed time as before.
		var today = siteToday();
		var day = String( app.created_day || '' );
		var days = today && /^\d{4}-\d{2}-\d{2}$/.test( day )
			? Math.round( ( Date.parse( today + 'T00:00:00Z' ) - Date.parse( day + 'T00:00:00Z' ) ) / 86400000 )
			: Math.floor( ( Date.now() - d.getTime() ) / 86400000 );
		if ( days <= 0 ) { return __( 'today', 'vakanssi' ); }
		if ( days > 30 ) { return app.created_at_display || ''; }
		/* translators: %d: days since the application arrived, short ("3d ago"). */
		return sprintf( _n( '%dd ago', '%dd ago', days, 'vakanssi' ), days );
	}

	/**
	 * Today's date (Y-m-d) in the site's time zone, from the UTC offset the
	 * server localized (a string, as wp_localize_script() prints scalars), or
	 * '' without one.
	 *
	 * @return {string} Date, or ''.
	 */
	function siteToday() {
		var offset = parseInt( settings.siteUtcOffset, 10 );
		if ( ! /^-?\d+$/.test( String( settings.siteUtcOffset ) ) || ! isFinite( offset ) ) { return ''; }
		return new Date( Date.now() + ( offset * 1000 ) ).toISOString().slice( 0, 10 );
	}

	/**
	 * A stored rating as the 0-4 scale every reader here shows and compares:
	 * the card, the drawer's stars and the click that clears them. The rating
	 * route refuses a value outside 0-4 and the service clamps one, but a
	 * direct database edit or third-party code can store more, so it is
	 * capped at 4 (as the List column and the profile do) and anything below
	 * one is unrated.
	 *
	 * @param {*} rating Stored rating.
	 * @return {number} 0-4.
	 */
	function ratingValue( rating ) {
		var n = parseInt( rating, 10 ) || 0;
		return n < 0 ? 0 : Math.min( 4, n );
	}

	/* ------------------------------------------------------------------
	 * Rating writes and rating freshness.
	 *
	 * Rating writes are kept per APPLICATION, for the whole page, not per
	 * drawer: the drawer is one Profile that switches id in place (and the
	 * Board unmounts it on close), so a per-drawer record let A, then B, then
	 * A again send a second write for A while the first was still in flight,
	 * and the operator's last click could lose to their own earlier one. One
	 * write per application at a time; a click while one is in flight is held
	 * and sent when it answers, claiming the score that write stored. A
	 * failure or a 409 drops the held click. What the server answered goes
	 * through takeRating() with the host that started the write; a refused
	 * write is also told to the drawer showing that application
	 * (ratingDrawer), which says why or reloads.
	 * ------------------------------------------------------------------ */
	var ratingWrites = {};
	var ratingDrawer = null;

	/**
	 * The page-wide rating write record for an application.
	 *
	 * @param {number} id Application id.
	 * @return {Object} { busy, queued, target, host }
	 */
	function ratingWriteFor( id ) {
		if ( ! ratingWrites[ id ] ) {
			ratingWrites[ id ] = { busy: false, queued: null, target: null, host: null };
		}
		return ratingWrites[ id ];
	}

	/**
	 * The open drawer's rating handle, when it shows `id`.
	 *
	 * @param {number} id Application id.
	 * @return {Object|null} { id, fail, reload } or null.
	 */
	function ratingDrawerFor( id ) {
		return ( ratingDrawer && ratingDrawer.id === id ) ? ratingDrawer : null;
	}

	/**
	 * Send one rating write for `appId`, then any click held behind it.
	 *
	 * @param {number} appId    Application id.
	 * @param {number} next     Rating to store.
	 * @param {number} expected The stored rating it replaces (the precondition).
	 */
	function sendRatingWrite( appId, next, expected ) {
		var write = ratingWriteFor( appId );
		write.busy = true;
		write.queued = null;
		write.target = next;
		api( 'applications/' + appId + '/rating', { method: 'POST', data: { rating: next, expected_rating: expected } } )
			.then( function ( res ) {
				var stored = parseInt( res && res.rating, 10 ) || 0;
				write.busy = false;
				var queued = write.queued;
				write.queued = null;
				if ( null !== queued && queued !== stored ) {
					// Sent first, so the drawer goes on showing the held click.
					sendRatingWrite( appId, queued, stored );
				}
				takeRating( write.host, appId, { source: 'write', rating: stored, at: ( res && res.updated_at ) || '', replaced: expected } );
			} )
			.catch( function ( err ) {
				var current = err && err.conflict && err.conflict.current && err.conflict.current.application;
				var hasCurrent = !! current && undefined !== current.rating && null !== current.rating;
				write.busy = false;
				write.queued = null;
				var drawer = ratingDrawerFor( appId );
				if ( drawer ) {
					// Tell the user, so a refused star-click does not just snap
					// back with no explanation.
					drawer.fail( ( err && err.message ) || __( 'The rating could not be saved.', 'vakanssi' ) );
				}
				if ( hasCurrent ) {
					// The 409 carries the server's current row: show its rating
					// (unless something newer is already shown), not the
					// attempted one.
					takeRating( write.host, appId, { source: 'conflict', rating: parseInt( current.rating, 10 ) || 0, at: current.updated_at || '' } );
					return;
				}
				// Any other failure: back to server truth.
				if ( drawer ) {
					drawer.reload();
				}
			} );
	}

	/**
	 * The newest click still pending for an application (held, or the one in
	 * flight), or undefined when no rating write is out for it. A drawer GET
	 * that lands meanwhile shows this, not the rating it read.
	 *
	 * @param {number} id Application id.
	 * @return {*} Pending rating, or undefined.
	 */
	function pendingRating( id ) {
		var write = ratingWrites[ id ];
		if ( ! write || ! write.busy ) {
			return undefined;
		}
		return null !== write.queued ? write.queued : write.target;
	}

	/**
	 * A rating host: one screen that shows ratings (the Board's cards, the
	 * List's rows) and the drawer over it. Its record is the ONLY owner of a
	 * shown rating: cards, List cells and the drawer render `ratingOf( id )`,
	 * never a rating field on a row or a payload, so a row merged in from
	 * anywhere cannot change what is shown. takeRating() is the only writer
	 * of the record; subscribers hear about every rating it takes.
	 *
	 * `shown( id )` (optional) answers { rating, at } for what the screen
	 * showed before anything was recorded (the List's server-rendered cell),
	 * or null.
	 *
	 * Per application the record holds the newest rating taken, the
	 * updated_at it came with and the source it came from, plus a token
	 * that changes every time one is taken. `epoch` is part of the token and
	 * moves on every full board load, so a read that went out before a load
	 * never matches a token issued after it.
	 *
	 * @param {Function} [shown] ( id ) => { rating, at } | null.
	 * @return {Object} Host.
	 */
	function createRatingHost( shown ) {
		var epoch = 0;
		var seq = {};
		var rec = {};
		var listeners = [];
		return {
			shown: shown || function () { return null; },
			// Tie reads (see takeRating()): one out per id, each tie asked once.
			asks: {},
			token: function ( id ) {
				return epoch + ':' + ( seq[ id ] || 0 );
			},
			recorded: function ( id ) {
				return Object.prototype.hasOwnProperty.call( rec, id ) ? rec[ id ] : null;
			},
			// The rating to show for `id` (as stored; ratingValue() caps it),
			// or undefined when none was taken.
			ratingOf: function ( id ) {
				return Object.prototype.hasOwnProperty.call( rec, id ) ? rec[ id ].value : undefined;
			},
			record: function ( id, when, value, source ) {
				seq[ id ] = ( seq[ id ] || 0 ) + 1;
				rec[ id ] = { at: when ? String( when ) : '', value: value, source: source };
			},
			subscribe: function ( fn ) {
				listeners.push( fn );
				return function () {
					listeners = listeners.filter( function ( l ) { return l !== fn; } );
				};
			},
			notify: function ( id ) {
				listeners.slice().forEach( function ( l ) { l( id ); } );
			},
			// A full load: reads from before it can no longer match.
			newEpoch: function () {
				epoch += 1;
			},
		};
	}

	/**
	 * The ONLY writer of a host's record, so the only way a rating reaches a
	 * card, a List row or the drawer. Every source says what it knows: the
	 * rating and the row's updated_at it came with. A value is taken when it
	 * is newer than the one recorded (or, with nothing recorded, than what
	 * the screen showed), so a slow answer never rolls a card back past a
	 * newer one.
	 *
	 * Sources, and how each settles an exact tie (updated_at has one-second
	 * resolution, so two values from the same second cannot be ordered by
	 * time):
	 * - 'write': this page's save answered (the stored rating). A tie is
	 *   taken when the recorded rating is the one this write replaced
	 *   (`replaced`) AND was itself recorded from this page's own write: the
	 *   server checked it was current, so the write came after it. Recorded
	 *   from anything else in that second (a teammate may have set it back
	 *   to the same value after the write), it asks.
	 * - 'conflict': the current row a 409 carried.
	 * - 'read' / 'ask': the drawer's GET, or a tie read. Issued at `token`:
	 *   when nothing was taken since it went out (same token, same epoch) it
	 *   is taken whatever its time, being the server's newest; otherwise as
	 *   below.
	 * - 'row': a full row another answer carried (an Edit details save, the
	 *   current row a details 409 carried when it is adopted).
	 * - 'delta': a live-update row.
	 * - 'load': a card put on screen from a server row (a full load, a later
	 *   page, a new card from the live feed).
	 * For the rest, at a tie: the same rating changes nothing; a different
	 * one keeps what is shown and asks the server once.
	 *
	 * Subscribers (the Board, the List, the open drawer) hear every call, so
	 * the drawer also stops showing a click of its own once that write has
	 * answered, whatever was taken.
	 *
	 * @param {Object} host Rating host (createRatingHost()).
	 * @param {number} id   Application id.
	 * @param {Object} news { source, rating, at, token, replaced }.
	 */
	function takeRating( host, id, news ) {
		var rec = host.recorded( id );
		var screen = rec ? null : host.shown( id );
		var curAt = '';
		var curValue = news.rating;
		if ( rec ) {
			curAt = rec.at;
			curValue = rec.value;
		} else if ( screen ) {
			curAt = screen.at ? String( screen.at ) : '';
			curValue = screen.rating;
		}
		var when = news.at ? String( news.at ) : '';
		var verdict;
		if ( ( 'read' === news.source || 'ask' === news.source ) && news.token === host.token( id ) ) {
			verdict = 'take';
		} else if ( ! curAt ) {
			verdict = 'take';
		} else if ( ! when || when < curAt ) {
			verdict = 'keep';
		} else if ( when > curAt ) {
			verdict = 'take';
		} else if ( ratingValue( news.rating ) === ratingValue( curValue ) ) {
			verdict = 'keep';
		} else if ( 'write' === news.source && rec && 'write' === rec.source && undefined !== news.replaced && ratingValue( rec.value ) === ratingValue( news.replaced ) ) {
			verdict = 'take';
		} else {
			verdict = 'ask';
		}

		if ( 'take' === verdict ) {
			host.record( id, when, news.rating, news.source );
		}
		host.notify( id );
		if ( 'ask' === verdict ) {
			askRating( host, id, when + '|' + ratingValue( news.rating ) );
		}
	}

	/**
	 * Whether a rating differs from the one a host shows for `id` and is
	 * newer than it, by the same clock takeRating() keeps: what the screen
	 * would announce as a teammate's rating change. Reads only; takeRating()
	 * still decides what is shown.
	 *
	 * @param {Object} host Rating host.
	 * @param {number} id   Application id.
	 * @param {Object} news { rating, at }.
	 * @return {boolean} True when it is news.
	 */
	function ratingIsNews( host, id, news ) {
		var rec = host.recorded( id );
		var cur = rec ? { rating: rec.value, at: rec.at } : host.shown( id );
		if ( ! cur || undefined === cur.rating || ratingValue( news.rating ) === ratingValue( cur.rating ) ) {
			return false;
		}
		var curAt = cur.at ? String( cur.at ) : '';
		var when = news.at ? String( news.at ) : '';
		return ! curAt || when > curAt;
	}

	/**
	 * Ask the server for one application's rating after a tie (see
	 * takeRating()). One read at a time per application, and never twice
	 * for the same tie while the reads succeed (a failed read forgets them).
	 * `track_view=0`: a background read must not mark the application
	 * viewed.
	 *
	 * @param {Object} host Rating host.
	 * @param {number} id   Application id.
	 * @param {string} key  The tie (updated_at and rating), asked once.
	 */
	function askRating( host, id, key ) {
		var ask = host.asks[ id ] || ( host.asks[ id ] = { inflight: false, again: false, asked: {} } );
		if ( ask.asked[ key ] ) {
			return;
		}
		ask.asked[ key ] = true;
		if ( ask.inflight ) {
			ask.again = true;
			return;
		}
		runRatingAsk( host, id, ask );
	}

	function runRatingAsk( host, id, ask ) {
		ask.inflight = true;
		var token = host.token( id );
		api( 'applications/' + id + '?track_view=0' )
			.then( function ( payload ) {
				var app = payload && payload.application;
				if ( app ) {
					takeRating( host, id, { source: 'ask', rating: app.rating, at: app.updated_at, token: token } );
				}
			} )
			.catch( function () {
				// Nothing to show: the card keeps its rating. Forget the ties
				// asked about, so the next delivery or load of one asks again.
				ask.asked = {};
			} )
			.then( function () {
				ask.inflight = false;
				if ( ask.again ) {
					ask.again = false;
					runRatingAsk( host, id, ask );
				}
			} );
	}

	/**
	 * A 0-4 star rating glyph, or null when unrated. Reads the rating through
	 * ratingValue(), so a card never says "Rated 5 of 4".
	 *
	 * @param {number} rating Rating 0-4.
	 * @param {string} [id]   Element id, so a card can name itself from it.
	 * @return {Object|null} Element, or null when unrated.
	 */
	function stars( rating, id ) {
		rating = ratingValue( rating );
		if ( rating < 1 ) { return null; }
		// Filled (amber) + empty (faint) as separate spans so the two read at
		// different weights; the shape (★ vs ☆) carries the meaning, colour is
		// secondary. role="img" + aria-label state the value for assistive
		// tech (a plain span's aria-label is not a name).
		return el( 'span', { id: id, className: 'vakanssi-stars', role: 'img', 'aria-label': sprintf( /* translators: %d: rating. */ __( 'Rated %d of 4', 'vakanssi' ), rating ) },
			el( 'span', { className: 'vakanssi-stars-on', 'aria-hidden': 'true' }, '★★★★'.slice( 0, rating ) ),
			el( 'span', { className: 'vakanssi-stars-off', 'aria-hidden': 'true' }, '☆☆☆☆'.slice( rating ) ) );
	}

	/**
	 * The "CV on file" indicator icon (inline SVG paperclip — never an emoji, so
	 * it renders and themes consistently). Decorative; the wrapping span carries
	 * the label.
	 *
	 * @return {Object} SVG element.
	 */
	function cvIcon() {
		return el( 'svg', {
			className: 'vakanssi-icon',
			viewBox: '0 0 24 24',
			width: 14,
			height: 14,
			fill: 'none',
			stroke: 'currentColor',
			strokeWidth: 1.7,
			strokeLinecap: 'round',
			strokeLinejoin: 'round',
			'aria-hidden': 'true',
			focusable: 'false',
		}, el( 'path', { d: 'M21.44 11.05l-9.19 9.19a6 6 0 0 1-8.49-8.49l9.19-9.19a4 4 0 0 1 5.66 5.66l-9.2 9.19a2 2 0 0 1-2.83-2.83l8.49-8.48', fill: 'none' } ) );
	}

	/**
	 * The search field's leading magnifier icon (inline SVG). Decorative.
	 *
	 * @return {Object} SVG element.
	 */
	function searchIcon() {
		return el( 'svg', {
			className: 'vakanssi-icon vakanssi-search-icon',
			viewBox: '0 0 24 24',
			width: 16,
			height: 16,
			fill: 'none',
			stroke: 'currentColor',
			strokeWidth: 1.8,
			strokeLinecap: 'round',
			strokeLinejoin: 'round',
			'aria-hidden': 'true',
			focusable: 'false',
		}, el( 'circle', { cx: 11, cy: 11, r: 8, fill: 'none' } ), el( 'path', { d: 'M21 21l-4.3-4.3', fill: 'none' } ) );
	}

	/**
	 * One character a reader can see: anything outside the blank class of
	 * Support\VisibleText::BLANK_CLASS (the same class settings-pipeline.js
	 * uses), so a title of only no-break or zero-width spaces is no title here
	 * as it is on the server's screens. String.prototype.trim() misses the
	 * zero-width and format characters.
	 */
	var VISIBLE_CHAR = /[^\s\p{Z}\p{Cc}\p{Cf}\u115F\u1160\u3164\uFFA0\u2800\u034F\u17B4\u17B5\u180B-\u180F\uFE00-\uFE0F\u{E0000}-\u{E0FFF}]/u;

	/**
	 * The job name staff see for an application: its job title, "(no title)"
	 * when the job has none (WordPress lets a job be published untitled; the
	 * API then sends an empty string), or '' when the application has no job
	 * at all. Mirrors Support\JobTitle::for_job(), which also names a job
	 * that is gone "(no title)": its snapshot is empty only if it was untitled.
	 *
	 * @param {Object} app Application (or related application) row.
	 * @return {string} The name to show, or '' for an application with no job.
	 */
	function jobLabel( app ) {
		var title = app && app.job_title ? String( app.job_title ) : '';
		if ( VISIBLE_CHAR.test( title ) ) {
			return title;
		}
		return app && app.job_id ? __( '(no title)', 'vakanssi' ) : '';
	}

	/**
	 * Human label for an application status (used in the "Candidate history"
	 * bridge — the person's other applications across jobs).
	 *
	 * @param {string} status Application status.
	 * @return {string}
	 */
	function statusLabel( status ) {
		switch ( status ) {
			case 'hired': return __( 'Hired', 'vakanssi' );
			case 'rejected': return __( 'Rejected', 'vakanssi' );
			case 'withdrawn': return __( 'Withdrawn', 'vakanssi' );
			case 'active': return __( 'Active', 'vakanssi' );
			default: return status ? status.charAt( 0 ).toUpperCase() + status.slice( 1 ) : '';
		}
	}

	/**
	 * The candidate initials monogram chip (avatar fallback), or null. Colour +
	 * initials are computed server-side (Support\Monogram) so the same person
	 * always gets the same chip across cards and list rows. Decorative — the
	 * name is adjacent — so it is aria-hidden.
	 *
	 * @param {Object} m Monogram { initials, bg, fg }.
	 * @return {Object|null}
	 */
	function monogram( m ) {
		if ( ! m || ! m.initials ) { return null; }
		return el( 'span', {
			className: 'vakanssi-monogram',
			'aria-hidden': 'true',
			style: { backgroundColor: m.bg, color: m.fg },
		}, m.initials );
	}

	/**
	 * A single application card.
	 */
	/**
	 * Extension slot: quiet markers on a board card, beside the built-in
	 * "Withdrawn" one. For application-level flags a recruiter has to see while
	 * scanning a column, without opening each card. Keep them to a word or two: a card is
	 * small, and anything with depth belongs in a drawer panel.
	 *
	 * The card data is whatever `vakanssi/rest/applications_payload` left on the
	 * row, so a module adds its field there and renders it here.
	 *
	 * A descriptor's optional `label` is plain text announced in place of the
	 * marker's node: the card's description is built from its rendered parts
	 * (see Card; since 1.3.8 markers are read in the description, after the
	 * card's name), so with a label the node is hidden from assistive tech and
	 * the label is read; without one the node's own text is read, and an
	 * icon-only node says nothing.
	 *
	 * @param {Object} app One shaped application row.
	 * @return {Array} `{ id, node, label }` descriptors.
	 */
	function cardMarkers( app ) {
		if ( ! wp.hooks || ! wp.hooks.applyFilters ) {
			return [];
		}
		var markers = wp.hooks.applyFilters( 'vakanssi.pipeline.card_markers', [], app );
		return ( markers || [] ).filter( function ( m ) {
			return m && m.node;
		} );
	}

	/**
	 * The small "leaving" arrow on the Withdrawn pill (Lucide log-out), so the
	 * status is not told by the pill's words and colour alone. Decorative: the
	 * pill's text is the label. It points out of the door, so RTL mirrors it
	 * (see pipeline.css).
	 *
	 * @return {Object} SVG element.
	 */
	function withdrawnIcon() {
		return el( 'svg', {
			className: 'vakanssi-withdrawn-icon',
			viewBox: '0 0 24 24',
			width: 12,
			height: 12,
			fill: 'none',
			stroke: 'currentColor',
			strokeWidth: 2.2,
			strokeLinecap: 'round',
			strokeLinejoin: 'round',
			'aria-hidden': 'true',
			focusable: 'false',
		},
		el( 'path', { d: 'M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4' } ),
		el( 'path', { d: 'M16 17l5-5-5-5' } ),
		el( 'path', { d: 'M21 12H9' } ) );
	}

	function Card( props ) {
		var app = props.app;
		var markers = cardMarkers( app );
		// The card is a button, and a button's accessible name replaces its
		// content for assistive tech. A hand-built aria-label kept dropping
		// parts of the card, so both the name and the description are taken
		// from the rendered parts instead: every part that carries meaning has
		// an id, and purely visual glyphs are aria-hidden. The NAME is who and
		// what (the person, the job, Withdrawn), so moving through a column
		// reads one short identity per card; everything else (markers, "new",
		// the date, the rating, the CV and "+N" signals) is the DESCRIPTION,
		// which a screen reader reads after a pause. A part added to the card
		// without an id here is simply not announced, never announced wrongly.
		var idBase = 'vakanssi-card-' + app.id + '-';
		var nameParts = [];
		var descParts = [];
		function partId( list, name ) {
			var id = idBase + name;
			list.push( id );
			return id;
		}
		var nameId = partId( nameParts, 'name' );
		var jobId = partId( nameParts, 'job' );
		var withdrawn = 'withdrawn' === app.status
			? el( 'span', { id: partId( nameParts, 'status' ), className: 'vakanssi-card-withdrawn' }, withdrawnIcon(), __( 'Withdrawn', 'vakanssi' ) )
			: null;
		var markerEls = markers.map( function ( m, i ) {
			// A marker with a label is announced by that label; its visual node
			// is hidden from assistive tech so it is not read twice.
			return el( 'span', { key: m.id || ( 'marker-' + i ), id: partId( descParts, 'marker-' + i ), className: 'vakanssi-card-marker' },
				m.label ? el( 'span', { 'aria-hidden': 'true' }, m.node ) : m.node,
				m.label ? el( 'span', { className: 'screen-reader-text' }, m.label ) : null
			);
		} );
		// Unviewed is shown visually via the .vakanssi-card--new tint + accent
		// edge (see CSS); this stays for screen readers only.
		var newMarker = app.is_new
			? el( 'span', { id: partId( descParts, 'new' ), className: 'screen-reader-text' }, __( 'New, not yet viewed', 'vakanssi' ) )
			: null;
		var dateText = app.created_at ? timeAgo( app ) : '';
		var dateEl = el( 'span', { id: dateText ? partId( descParts, 'date' ) : undefined, className: 'vakanssi-card-date' }, dateText );
		// The host's record (props.rating), never the row's own field.
		var ratingEl = ratingValue( props.rating ) ? stars( props.rating, partId( descParts, 'rating' ) ) : null;
		var cvEl = app.has_cv
			? el( 'span', { id: partId( descParts, 'cv' ), className: 'vakanssi-card-cv', title: __( 'CV on file', 'vakanssi' ), 'aria-label': __( 'CV on file', 'vakanssi' ), role: 'img' }, cvIcon() )
			: null;
		var relatedCount = parseInt( app.related_count, 10 ) || 0;
		var relatedLabel = relatedCount
			? sprintf(
				/* translators: %d: number of other applications by this person. */
				_n( '%d other application by this person', '%d other applications by this person', relatedCount, 'vakanssi' ),
				relatedCount
			)
			: '';
		// role="img": a plain span's aria-label is not a name (ARIA prohibits
		// it on a generic element), so without a role the label is not
		// reliably announced. The inner dir="ltr" span isolates the "+N" so a
		// right-to-left page does not reorder it to "N+". The pill itself keeps
		// the page's direction, like every element around it, so an element
		// with one-sided logical spacing never has that spacing flipped.
		var relatedEl = relatedCount
			? el( 'span', {
				id: partId( descParts, 'related' ),
				className: 'vakanssi-card-related',
				role: 'img',
				title: relatedLabel,
				'aria-label': relatedLabel,
			}, el( 'span', { dir: 'ltr' }, '+' + relatedCount ) )
			: null;

		return el(
			'div',
			{
				className: 'vakanssi-card' + ( app.is_new ? ' vakanssi-card--new' : '' ) + ( 'withdrawn' === app.status ? ' vakanssi-card--withdrawn' : '' ) + ( props.movedId && props.movedId === app.id ? ' vakanssi-card--moved' : '' )
					+ ( settings.canMove ? ' vakanssi-card--draggable' : '' ),
				// Must be a real boolean: `draggable` is an enumerated attribute that
				// only honours "true"/"false", and wp_localize_script stringifies
				// canMove to "1" — which is invalid and leaves the card NOT draggable.
				draggable: !! settings.canMove,
				onDragStart: function ( e ) { e.dataTransfer.setData( 'text/plain', String( app.id ) ); },
				onClick: function () { props.onOpen( app ); },
				onKeyDown: function ( e ) {
					// Activate with Enter or Space, like a native button.
					if ( 'Enter' === e.key || ' ' === e.key || 'Spacebar' === e.key ) {
						e.preventDefault();
						props.onOpen( app );
					}
				},
				tabIndex: 0,
				role: 'button',
				'aria-labelledby': nameParts.join( ' ' ),
				'aria-describedby': descParts.length ? descParts.join( ' ' ) : undefined,
			},
			monogram( app.monogram ),
			el( 'div', { className: 'vakanssi-card-main' },
			el( 'div', { id: nameId, className: 'vakanssi-card-name' }, app.candidate_name || __( '(no name)', 'vakanssi' ) ),
			el( 'div', { id: jobId, className: 'vakanssi-card-meta' }, jobLabel( app ) ),
			withdrawn,
			markerEls,
			el(
				'div',
				{ className: 'vakanssi-card-facts' },
				newMarker,
				dateEl,
					el( 'span', { className: 'vakanssi-card-signals' },
						ratingEl,
						cvEl,
						relatedEl
					)
			)
			)
		);
	}

	/**
	 * A pipeline column for one stage.
	 */
	function Column( props ) {
		var stage = props.stage;
		// Drop-zone affordance: highlight the column while a card is dragged over it.
		var overState = useState( false );
		var over = overState[ 0 ];
		var setOver = overState[ 1 ];

		// Collapsed closed stage: a narrow strip that still shows the stage name
		// and its count (click, Enter/Space, or drag-over to expand). Replaces the
		// old "remove the column" behavior so a stage's applications can never look
		// like they went missing from the board.
		if ( props.collapsed ) {
			return el(
				'div',
				{
					className: 'vakanssi-col vakanssi-col--collapsed',
					role: 'button',
					tabIndex: 0,
					title: __( 'Expand', 'vakanssi' ),
					'aria-label': sprintf( /* translators: 1: stage name, 2: number of applications. */ __( 'Expand %1$s, %2$d application(s)', 'vakanssi' ), stage.name, props.apps.length ),
					onClick: function () { if ( props.onExpand ) { props.onExpand(); } },
					onKeyDown: function ( e ) {
						if ( ( 'Enter' === e.key || ' ' === e.key ) && props.onExpand ) { e.preventDefault(); props.onExpand(); }
					},
					onDragOver: function ( e ) {
						// Dragging a card onto a collapsed stage expands the board so it can be dropped.
						if ( settings.canMove ) { e.preventDefault(); if ( props.onExpand ) { props.onExpand(); } }
					},
				},
				el( 'span', { className: 'vakanssi-col-collapsed-count', style: { background: stage.color || '#29524c' } }, props.apps.length ),
				el( 'span', { className: 'vakanssi-col-collapsed-name' }, stage.name )
			);
		}

		return el(
			'div',
			{
				className: 'vakanssi-col' + ( over ? ' is-dragover' : '' ),
				onDragOver: function ( e ) { if ( settings.canMove ) { e.preventDefault(); setOver( true ); } },
				onDragLeave: function ( e ) {
					// Ignore leaves into a child element (relatedTarget still inside the column).
					if ( ! ( e.relatedTarget && e.currentTarget.contains( e.relatedTarget ) ) ) { setOver( false ); }
				},
				onDrop: function ( e ) {
					if ( ! settings.canMove ) { return; }
					e.preventDefault();
					setOver( false );
					var id = parseInt( e.dataTransfer.getData( 'text/plain' ), 10 );
					if ( id ) { props.onMove( id, stage.id ); }
				},
			},
			el(
				'div',
				{ className: 'vakanssi-col-head', style: { borderBottomColor: stage.color || '#29524c' } },
				stage.name,
				el( 'span', { className: 'vakanssi-col-count' }, props.apps.length )
			),
			el(
				'div',
				{ className: 'vakanssi-col-body' },
				props.apps.map( function ( app ) {
					var cardProps = { key: app.id, app: app, rating: props.ratingOf( app.id ), onOpen: props.onOpen, movedId: props.movedId };
					return el( Card, cardProps );
				} )
			)
		);
	}

	/**
	 * Shared move flow: stage-change request → optional reject/offer confirm →
	 * REST call → callback. Extracted from the Board so the List drawer host
	 * (below) can reuse the exact same REST semantics and confirm-modal
	 * markup/strings instead of a second, drifting copy.
	 *
	 * The Board wires optimistic update + reconcile + error-restore through
	 * `onOptimistic`/`onApplied`/`onError`; the List host has no client-side
	 * apps array to optimistically mutate, so it passes `onOptimistic: null`
	 * and patches the row DOM from `onApplied` instead (see D4 in the plan).
	 *
	 * Every move sends `prevStageId` (when known) as `expected_from_stage_id`
	 * — the compare-and-swap precondition PipelineService::move() checks
	 * against the LIVE row. A live mismatch comes back as a 409
	 * `vakanssi_conflict` instead of silently overwriting a teammate's
	 * concurrent move; `force:true` (a "Move anyway" retry after such a
	 * conflict has already been shown to the user) deliberately omits the
	 * precondition so the retry can't just 409 again on the same stale value.
	 *
	 * @param {Array}  stages    Current stage list (id/name/type/color).
	 * @param {Object} callbacks {
	 *   onOptimistic: function(appId, stageId)|null,
	 *   onApplied:    function(res, appId, stageId),
	 *   onError:      function(err, appId, prevStageId, stageId),
	 * }
	 * @return {Object} { requestMove: function(appId, stageId, prevStageId, candidateName, force, status), confirmModal: Object|null }.
	 */
	function useMoveFlow( stages, callbacks ) {
		var pendingState = useState( null );
		var pending = pendingState[ 0 ];
		var setPending = pendingState[ 1 ];

		function stageById( id ) {
			return stages.filter( function ( s ) { return s.id === id; } )[ 0 ];
		}

		function move( appId, stageId, notify, prevStageId, force, status ) {
			if ( callbacks.onOptimistic ) {
				callbacks.onOptimistic( appId, stageId );
			}

			var data = { stage_id: stageId };
			// Explicit choice only: absent means "automatic" (the template's
			// enabled flag decides server-side); true forces the send even
			// when that flag is off; false suppresses it.
			if ( 'boolean' === typeof notify ) {
				data.notify = notify;
			}
			// Absent/null prevStageId means "no precondition" (legacy
			// last-write-wins); force:true skips it too, even when a
			// prevStageId is available — see the docblock above.
			if ( ! force && null !== prevStageId && undefined !== prevStageId ) {
				data.expected_from_stage_id = prevStageId;
			}

			api( 'applications/' + appId + '/move', { method: 'POST', data: data } )
				.then( function ( res ) {
					callbacks.onApplied( res, appId, stageId );
				} )
				.catch( function ( err ) {
					// The status this move was decided on rides along, so a
					// "Try again" decides the prompt the same way.
					callbacks.onError( err, appId, prevStageId, stageId, status );
				} );
		}

		function requestMove( appId, stageId, prevStageId, candidateName, force, status ) {
			var stage = stageById( stageId );
			// Every move into a lost/won stage offers the email choice — the
			// template's "enabled" flag only governs AUTOMATIC sending (bulk
			// moves, API), so it must not silently hide the option here. This
			// still applies to a forced "Move anyway" retry: force only
			// affects the CAS precondition on the eventual move() call below,
			// never this prompt.
			//
			// An open stage asks too when entering it emails the candidate by
			// itself (GET /stages `emails_on_entry`, a module that emails on entry):
			// automation sets the default, it never removes the choice. Bulk
			// moves keep their own confirm and API callers that send no
			// `notify` keep the automatic send.
			//
			// Not for an application this client believes is withdrawn: the
			// move keeps `withdrawn` and the stage-entry sender never emails
			// one, so the prompt would promise a mail that is not sent. The
			// move then says `notify: false` itself, so a belief that is out
			// of date (a teammate reopened them) still sends nothing the
			// operator was not asked about. An unknown status asks.
			var automatedOpen = !! stage && 'open' === stage.type && true === stage.emails_on_entry;
			if ( automatedOpen && 'withdrawn' === status ) {
				move( appId, stageId, false, prevStageId, force, status );
				return;
			}
			var emails = stage && ( 'lost' === stage.type || 'won' === stage.type || automatedOpen );
			if ( ! emails ) {
				move( appId, stageId, undefined, prevStageId, force, status );
				return;
			}
			setPending( {
				appId: appId,
				stage: stage,
				prevStageId: prevStageId,
				force: force,
				status: status,
				name: candidateName || __( 'this candidate', 'vakanssi' ),
				autoEnabled: autoSends( stage ),
			} );
		}

		/**
		 * Whether this stage's email goes out on its own. An automated open
		 * stage only asks when its rule is on, so for it the answer is yes.
		 *
		 * @param {Object} stage Destination stage.
		 * @return {boolean} True when the email is sent automatically.
		 */
		function autoSends( stage ) {
			if ( 'lost' === stage.type ) {
				return !! settings.rejectEnabled;
			}
			if ( 'won' === stage.type ) {
				return !! settings.offerEnabled;
			}
			return true;
		}

		/**
		 * What the move will email, in the confirm's words.
		 *
		 * @param {Object} p The pending move.
		 * @return {string} Message.
		 */
		function promptText( p ) {
			var type = p.stage.type;
			if ( 'open' === type ) {
				/* translators: 1: candidate name, 2: stage name. */
				return sprintf( __( 'Moving %1$s to “%2$s” sends them the automated email for that stage, unless they have already had it.', 'vakanssi' ), p.name, p.stage.name );
			}
			if ( p.autoEnabled ) {
				return 'lost' === type
					? /* translators: 1: candidate name, 2: stage name. */ sprintf( __( 'Moving %1$s to “%2$s” sends them the rejection email.', 'vakanssi' ), p.name, p.stage.name )
					: /* translators: 1: candidate name, 2: stage name. */ sprintf( __( 'Moving %1$s to “%2$s” sends them the offer email.', 'vakanssi' ), p.name, p.stage.name );
			}
			return 'lost' === type
				? /* translators: 1: candidate name, 2: stage name. */ sprintf( __( 'Moving %1$s to “%2$s” can send them the rejection email. Automatic sending is off (Settings → Emails), so it goes out only if you choose to send it.', 'vakanssi' ), p.name, p.stage.name )
				: /* translators: 1: candidate name, 2: stage name. */ sprintf( __( 'Moving %1$s to “%2$s” can send them the offer email. Automatic sending is off (Settings → Emails), so it goes out only if you choose to send it.', 'vakanssi' ), p.name, p.stage.name );
		}

		var confirmModal = pending
			? el(
				Modal,
				{ title: __( 'Email the candidate?', 'vakanssi' ), onRequestClose: function () { setPending( null ); } },
				el( 'p', null, promptText( pending ) ),
				el( 'div', { className: 'vakanssi-drawer-actions' },
					el( Button, { variant: 'primary', onClick: function () { move( pending.appId, pending.stage.id, true, pending.prevStageId, pending.force, pending.status ); setPending( null ); } }, __( 'Send email & move', 'vakanssi' ) ),
					el( Button, { variant: 'secondary', style: { marginInlineStart: '8px' }, onClick: function () { move( pending.appId, pending.stage.id, false, pending.prevStageId, pending.force, pending.status ); setPending( null ); } }, __( 'Move without emailing', 'vakanssi' ) ),
					el( Button, { variant: 'tertiary', style: { marginInlineStart: '8px' }, onClick: function () { setPending( null ); } }, __( 'Cancel', 'vakanssi' ) )
				)
			)
			: null;

		return { requestMove: requestMove, confirmModal: confirmModal };
	}

	/**
	 * The label of a Refresh action that resyncs the whole screen: the List
	 * view's rows are a list, not a board, so its button says so.
	 *
	 * @param {boolean} isList True on the List view.
	 * @return {string} The button label.
	 */
	function refreshLabel( isList ) {
		return isList ? __( 'Refresh list', 'vakanssi' ) : __( 'Refresh board', 'vakanssi' );
	}

	/**
	 * Shared 409 `vakanssi_conflict` handler for a stage move — used by both
	 * the Board (drag-drop + its drawer) and the List drawer host, since a
	 * stale `expected_from_stage_id` can happen from either surface.
	 * `err.conflict.current` (see api.js's decorate()) is a FRESH GET of the
	 * application, always more trustworthy than whatever the local
	 * board/row believed, so this reconciles the ONE affected card/row to
	 * it, then surfaces what happened as either a `drawerConflict` banner
	 * (the drawer happens to be open on this exact application) or a toast.
	 *
	 * Both surfaces offer "Move to X anyway" (retries with `force:true` AND
	 * the FRESH stage id from the conflict payload — not the possibly
	 * still-stale value the caller started with — so a second genuine
	 * conflict still surfaces correctly instead of silently trusting stale
	 * data twice) and "Refresh" (a full resync, in case other cards/rows
	 * drifted too). `wp.components.Snackbar` only ever renders its FIRST
	 * action and silently drops the rest (with a dev warning), so the toast
	 * path keeps only the higher-value one; the drawer Banner has no such
	 * limit and gets both.
	 *
	 * `ctx` carries everything host-specific: `stages` (the current stage
	 * list), `reconcile(application|null)` (patch the one card/row from
	 * fresh data), `isDrawerOpen(appId)`, `setDrawerConflict(nextOrUpdater)`
	 * (the host's drawerConflict useState setter), `requestMove(appId,
	 * stageId, prevStageId, candidateName, force, status)` (moveFlow.requestMove),
	 * `refresh()` (resync everything — Board: load(); List: reload the
	 * page), `isList` (true on the List view, whose copy and Refresh
	 * button name the list, not the board), and `fromDrag` (true when the
	 * move was a card dropped on a column; only then does the copy say
	 * "while you were dragging").
	 *
	 * `changedBy` names who last MOVED the application (the server scopes the
	 * attribution to moves). When that is this same user, from another tab, window
	 * or device (`bySelf`), the server's own message says so and is shown as is.
	 *
	 * @param {Object} err              Decorated rejection from vakanssi.api (`err.conflict` present).
	 * @param {number} appId            The application the move targeted.
	 * @param {number} requestedStageId The stage id the user tried to move it to.
	 * @param {Object} ctx              Host-specific callbacks — see above.
	 * @return {void}
	 */
	function handleMoveConflict( err, appId, requestedStageId, ctx ) {
		var conflict = err.conflict;
		var current = ( conflict.current && conflict.current.application ) || null;

		ctx.reconcile( current );

		var candidateName = ( current && current.candidate_name ) || __( 'this candidate', 'vakanssi' );
		var currentStage = current ? ( ctx.stages || [] ).filter( function ( s ) { return s.id === current.stage_id; } )[ 0 ] : null;
		var currentStageName = currentStage ? currentStage.name : __( 'another stage', 'vakanssi' );
		var requestedStage = ( ctx.stages || [] ).filter( function ( s ) { return s.id === requestedStageId; } )[ 0 ];
		var requestedStageName = requestedStage ? requestedStage.name : '';
		var changedBy = conflict.changedBy;

		var message;
		if ( conflict.bySelf && err.message ) {
			message = err.message;
		} else if ( ctx.isList ) {
			message = changedBy
				? sprintfBdi(
					/* translators: 1: name of the teammate who made the change, 2: candidate name, 3: destination pipeline stage name. */
					__( '%1$s moved %2$s to “%3$s”; the list has been updated.', 'vakanssi' ),
					[ changedBy.name, candidateName, currentStageName ],
					[ true, true, false ]
				)
				: sprintfBdi(
					/* translators: 1: candidate name, 2: destination pipeline stage name. */
					__( '%1$s was moved to “%2$s” by a teammate; the list has been updated.', 'vakanssi' ),
					[ candidateName, currentStageName ],
					[ true, false ]
				);
		} else if ( changedBy && ctx.fromDrag ) {
			message = sprintfBdi(
				/* translators: 1: name of the teammate who made the change, 2: candidate name, 3: destination pipeline stage name. */
				__( '%1$s moved %2$s to “%3$s” while you were dragging; the board has been updated.', 'vakanssi' ),
				[ changedBy.name, candidateName, currentStageName ],
				[ true, true, false ]
			);
		} else {
			message = changedBy
				? sprintfBdi(
					/* translators: 1: name of the teammate who made the change, 2: candidate name, 3: destination pipeline stage name. */
					__( '%1$s moved %2$s to “%3$s”; the board has been updated.', 'vakanssi' ),
					[ changedBy.name, candidateName, currentStageName ],
					[ true, true, false ]
				)
				: sprintfBdi(
					/* translators: 1: candidate name, 2: destination pipeline stage name. */
					__( '%1$s was moved to “%2$s” by a teammate; the board has been updated.', 'vakanssi' ),
					[ candidateName, currentStageName ],
					[ true, false ]
				);
		}

		// Clears the banner only if it's still the one THIS conflict raised —
		// a toast can outlive 8s during which a DIFFERENT app's drawer/banner
		// may have opened, and this must never clobber that one.
		function clearIfMine( cur ) {
			return cur && cur.appId === appId ? null : cur;
		}

		var actions = [];
		// Omitted (not just disabled) when the requested stage can't be
		// resolved (e.g. the stage list is still loading) — a button reading
		// `Move to “” anyway` would be worse than not offering it.
		if ( requestedStageName ) {
			actions.push( {
				label: sprintf( /* translators: %s: pipeline stage name. */ __( 'Move to “%s” anyway', 'vakanssi' ), requestedStageName ),
				variant: 'primary',
				onClick: function () {
					ctx.setDrawerConflict( clearIfMine );
					ctx.requestMove( appId, requestedStageId, current ? current.stage_id : undefined, candidateName, true, current ? current.status : undefined );
				},
			} );
		}
		actions.push( {
			label: refreshLabel( ctx.isList ),
			onClick: function () {
				ctx.setDrawerConflict( clearIfMine );
				ctx.refresh();
			},
		} );

		if ( ctx.isDrawerOpen( appId ) ) {
			ctx.setDrawerConflict( { appId: appId, message: message, actions: actions } );
			return;
		}

		shared.ui.toast( {
			id: 'vakanssi-move-conflict-' + appId,
			tone: 'warning',
			autoDismiss: 8000,
			message: message,
			actions: actions.slice( 0, 1 ), // Snackbar renders one action only — see the docblock above.
		} );
	}

	/**
	 * What the Edit details Source input starts with: `source_field` from the
	 * server (ApplicationShape::source_field()), which is the name of a known
	 * source ("Careers page" for `native`) and the stored value for free text
	 * (`LinkedIn-Ads` stays `LinkedIn-Ads`; source_label would de-slug it).
	 * Older PHP behind a cached page sends no source_field, so the stored
	 * value is the fallback.
	 *
	 * This is also the dirty-diff baseline, so a save that leaves the field
	 * alone sends no source at all; and the server reads the name of the
	 * stored key as no change (ApplicationShape::source_from_input()), so a
	 * known source never becomes free text by being shown.
	 *
	 * @param {?Object} application The drawer payload's `application`.
	 * @return {string} The value to put in the input.
	 */
	function sourceFieldValue( application ) {
		if ( ! application ) { return ''; }
		if ( 'string' === typeof application.source_field ) { return application.source_field; }
		return application.source || '';
	}

	/**
	 * The source in the drawer header's "via …": the same text the Edit
	 * details input shows (`source_field`), so the header and the field
	 * below it never disagree. A known source reads by name ("Careers page"
	 * for `native`); anything else reads exactly as stored, never de-slugged
	 * (a typed `LinkedIn-Ads` stays `LinkedIn-Ads`). Older PHP behind a
	 * cached page sends no source_field: its source_label, then the stored
	 * value.
	 *
	 * @param {?Object} application The drawer payload's `application`.
	 * @return {string} The name, or '' when there is no source.
	 */
	function sourceHeaderName( application ) {
		if ( ! application ) { return ''; }
		if ( 'string' === typeof application.source_field ) { return application.source_field; }
		return application.source_label || application.source || '';
	}

	// The details-form fields EditForm edits — single source of truth for
	// dirtyDetailFields() below, so the diffed key set can never drift from
	// what Profile.startEdit()/EditForm actually read and write.
	var DETAIL_FIELD_KEYS = [ 'first_name', 'last_name', 'email', 'phone', 'source', 'linkedin_url', 'country' ];

	/**
	 * Which details-form fields actually changed since editing began — the
	 * exact partial payload EditForm.save() posts, so a field nobody touched
	 * (one a teammate might be concurrently editing) is never re-sent.
	 *
	 * Both `form` and `original` are always `|| ''`-normalized strings (see
	 * Profile.startEdit()), never `null`/`undefined`, so a plain strict
	 * `!==` is a safe, sufficient diff with no separate null-handling: a
	 * field that started and stayed blank compares `'' !== ''` (false, not
	 * dirty); a field the user blanked out compares e.g. `'' !== 'Old'`
	 * (true, dirty) and correctly SENDS the empty string so the clear takes
	 * effect server-side — that is not the same as omitting the key, which
	 * means "leave this field alone".
	 *
	 * @param {?Object} form     Current (possibly-edited) field values, or null outside an edit session.
	 * @param {?Object} original Snapshot startEdit() took when editing began, or null outside an edit session.
	 * @return {Object} Only the keys whose value differs from `original`, `{ [key]: value }`.
	 */
	function dirtyDetailFields( form, original ) {
		var out = {};
		if ( ! form || ! original ) {
			return out;
		}
		DETAIL_FIELD_KEYS.forEach( function ( key ) {
			if ( form[ key ] !== original[ key ] ) {
				out[ key ] = form[ key ];
			}
		} );
		return out;
	}

	/**
	 * The details-form conflict banner's message: attributed when the 409
	 * payload named the teammate who made the change, a generic fallback
	 * otherwise (best-effort attribution — see
	 * AbstractController::conflict_response(), which can return a null
	 * `changed_by` when no matching activity row exists). Mirrors
	 * handleMoveConflict's attributed/fallback pairing; kept as its own pure
	 * function (rather than inlined in EditForm) so it's independently
	 * Node-smoke-testable.
	 *
	 * When the newer edit was this same user's, from another tab, window or device
	 * (`bySelf`, see api.js's decorate()), it says so instead of naming them.
	 *
	 * When the change was the candidate's own reapplication (`cause`
	 * `reapplied` in the 409's data, AbstractController::conflict_response()),
	 * it says so: no one is named then.
	 *
	 * @param {?string} name     Attributed teammate's display name, or null.
	 * @param {boolean} [bySelf] True when the attributed person is this user.
	 * @param {?string} [cause]  The 409's `cause`, if any.
	 * @return {Array} sprintfBdi()-shaped node array — valid `el()` children.
	 */
	function detailsConflictMessage( name, bySelf, cause ) {
		if ( 'reapplied' === cause ) {
			return [ __( 'The candidate changed these details when they applied again. Nothing was saved yet; your edits are still in the form.', 'vakanssi' ) ];
		}
		if ( bySelf ) {
			return [ __( 'You already changed these details somewhere else (another tab, window or device). Nothing was saved yet; your edits are still in the form.', 'vakanssi' ) ];
		}
		return name
			? sprintfBdi(
				/* translators: %s: name of the teammate who made the change. */
				__( '%s updated this candidate’s details while you were editing. Nothing was saved yet; your edits are still in the form.', 'vakanssi' ),
				[ name ],
				[ true ]
			)
			: [ __( 'These details were changed while you were editing. Nothing was saved yet; your edits are still in the form.', 'vakanssi' ) ];
	}

	/**
	 * The board.
	 */
	function Board() {
		// Default to "All jobs" (0): the board shows every applicant across all jobs,
		// grouped by the shared default stages. job=0 tells the REST list not to
		// filter by job.
		// Filter state lives in the URL (?job=), not per-browser storage: a fresh
		// visit always shows every job, and a scoped view is explicit, bookmarkable,
		// and shared with the List view (the view-switch links carry ?job=). This is
		// what keeps the board from silently hiding applications behind a remembered
		// filter the List view doesn't share.
		function readJobFromUrl() {
			var m = window.location.search.match( /[?&]job=(\d+)/ );
			return m ? parseInt( m[ 1 ], 10 ) : 0;
		}
		var jobState = useState( readJobFromUrl );
		var jobId = jobState[ 0 ];
		var setJobIdRaw = jobState[ 1 ];
		function setJobId( id ) {
			setJobIdRaw( id );
			try {
				var url = new URL( window.location.href );
				if ( id ) { url.searchParams.set( 'job', String( id ) ); } else { url.searchParams.delete( 'job' ); }
				window.history.replaceState( {}, '', url.toString() );
				// Keep the List-view switch link carrying the same job so toggling
				// views preserves the filter instead of snapping back to All jobs.
				var listLink = document.querySelector( '.vakanssi-viewswitch__btn:not(.is-active)' );
				if ( listLink ) {
					var lurl = new URL( listLink.href, window.location.origin );
					if ( id ) { lurl.searchParams.set( 'job', String( id ) ); } else { lurl.searchParams.delete( 'job' ); }
					listLink.href = lurl.toString();
				}
			} catch ( e ) {
				// URL API unavailable: in-memory filtering still works this session.
			}
		}

		var stagesState = useState( [] );
		var stages = stagesState[ 0 ];
		var setStages = stagesState[ 1 ];

		var appsState = useState( null );
		var apps = appsState[ 0 ];
		var setApps = appsState[ 1 ];

		var drawerState = useState( null );
		var drawer = drawerState[ 0 ];
		var setDrawer = drawerState[ 1 ];

		// Mirrors `drawer`'s id synchronously (a plain ref, not state) so an
		// async move-response callback can check "is the drawer STILL open on
		// this app" against the CURRENT value even when that callback's own
		// closure was captured back at a now-stale render — see
		// handleMoveConflict's isDrawerOpen usage below. Kept in lockstep with
		// every setDrawer call (openCard / onClose).
		var drawerIdRef = useRef( 0 );

		/**
		 * Last known position of the open application inside its anchor column.
		 *
		 * Moving the open card takes it out of that column, and the board keeps the
		 * drawer open, so the live index goes to -1. Holding the last one means
		 * Next still steps to what is now at that index (removing item i leaves its
		 * successor there) instead of the sequence dying on the first move. Reset
		 * whenever a different application is opened.
		 */
		var navIndexRef = useRef( -1 );

		// A stale-move conflict (409) banner for the CURRENTLY open drawer, or
		// null — { appId, message, actions }. Set by handleMoveConflict() via
		// useMoveFlow's onError below; cleared whenever the drawer closes or
		// switches to a different application, or a fresh move for this same
		// app resolves (onApplied).
		var drawerConflictState = useState( null );
		var drawerConflict = drawerConflictState[ 0 ];
		var setDrawerConflict = drawerConflictState[ 1 ];

		// D2: distinguishes "the board has no candidates" (apps === []) from
		// "the board failed to load" (apps stays null and this flips true) so a
		// REST/auth/network failure never renders as an empty board.
		var loadErrorState = useState( false );
		var loadError = loadErrorState[ 0 ];
		var setLoadError = loadErrorState[ 1 ];

		// D1: informational notice when load() hits MAX_LOAD_PAGES (or a later
		// page fails) and the board is showing fewer applications than exist.
		// Separate from the move-failure/conflict toasts (useMoveFlow's onError
		// below) so the two can never clobber each other.
		var pageNoticeState = useState( '' );
		var pageNotice = pageNoticeState[ 0 ];
		var setPageNotice = pageNoticeState[ 1 ];

		// D1: bumped on every load() call; async page-fetch callbacks compare
		// their captured sequence number against this ref (not a useState — it
		// must be readable synchronously inside stale closures without causing
		// its own re-render) to abandon work from a load() that's no longer
		// current, e.g. the user switched jobs mid-hydration.
		var loadSeqRef = useRef( 0 );

		// Focus-revalidation (returning to a background tab; see the
		// visibilitychange effect below): timestamp of when load()'s first page
		// last SUCCEEDED. 0 (never loaded) reads as "infinitely stale", which is
		// the right default - a tab that never finished its first load should
		// revalidate the moment it becomes visible.
		var lastLoadRef = useRef( 0 );

		// Whether a card drag is currently in progress - document-level
		// dragstart/dragend listeners (added below) keep this in sync rather
		// than threading an onDragStart/onDragEnd prop through Column/Card,
		// since both events bubble and Card is the only draggable element on
		// the board. dragend (unlike Column's onDrop) fires on the source
		// element even when a drag is cancelled or dropped outside any valid
		// column, so it is the only reliable place to always clear this. B3 did
		// not add this ref, so this is its first version; a later feature can
		// reuse it rather than adding a second one.
		var dragActiveRef = useRef( false );

		// Mirrors `apps` synchronously so load()'s error handling (below) can
		// read the LIVE "does the board already show real data" fact from
		// inside a long-lived event-listener closure that only re-subscribes
		// when `jobId` changes, not on every apps update (see the
		// visibilitychange effect below) - the same stale-closure problem
		// drawerIdRef solves for `drawer`.
		var appsRef = useRef( null );
		useEffect( function () { appsRef.current = apps; }, [ apps ] );

		// The Board's rating host (see createRatingHost()): the cards render
		// its record, and re-render whenever takeRating() takes one.
		var ratingHostRef = useRef( null );
		if ( ! ratingHostRef.current ) {
			ratingHostRef.current = createRatingHost();
		}
		var ratingVersionState = useState( 0 );
		var setRatingVersion = ratingVersionState[ 1 ];
		useEffect( function () {
			return ratingHostRef.current.subscribe( function () {
				setRatingVersion( function ( n ) { return n + 1; } );
			} );
			// eslint-disable-next-line react-hooks/exhaustive-deps -- a state setter is stable.
		}, [] );

		/**
		 * Cards just put on screen from server rows (a full load, a later
		 * page, a new card from the live feed): each carries its row's
		 * rating, which takeRating() checks against what is recorded.
		 *
		 * @param {Object[]} rows Rows now on the board.
		 */
		function takeLoadedRatings( rows ) {
			( rows || [] ).forEach( function ( a ) {
				takeRating( ratingHostRef.current, a.id, { source: 'load', rating: a.rating, at: a.updated_at } );
			} );
		}

		// Shared move flow (request → optional reject/offer confirm → REST call →
		// callback): the Board wires the same optimistic-update / reconcile /
		// restore behavior it always has, just routed through the extracted hook
		// so the List drawer host can reuse the confirm modal and REST call
		// verbatim instead of a second copy.
		// The just-moved application, kept until the user opens another card or
		// leaves the board — drives the card highlight + the drawer confirmation.
		var recentlyMovedState = useState( null ); // null or { id, stageId, stageName }.
		var recentlyMoved = recentlyMovedState[ 0 ];
		var setRecentlyMoved = recentlyMovedState[ 1 ];

		// The open drawer's latest server-known stage ({ id, stageId, status,
		// stageVersion, updatedAt, seq }). The drawer stays open on move, so its next move's CAS
		// precondition must be the stage the server last confirmed (a move's
		// response, or a conflict's fresh GET), not the one it was opened on.
		// The in-flight set below keeps a click during the round trip from
		// sending the pre-move stage and 409ing against the user's own move.
		var drawerStageState = useState( null );
		var drawerKnownStage = drawerStageState[ 0 ];
		var setDrawerKnownStage = drawerStageState[ 1 ];
		var drawerStageSeqRef = useRef( 0 );
		// Applications with a move in flight (app id -> how many), not just the
		// open one: a drawer reopened on an app whose move has not answered yet
		// must start locked too, and a second app's move must not unlock it.
		// A count, not a flag: the same app can have two moves in flight (move
		// it in the drawer, close the drawer and drag the card back, or drag it
		// twice), and the first answer must not unlock the drawer or bring its
		// position counter back while the second move is still waiting.
		var movingState = useState( {} );
		var moving = movingState[ 0 ];
		var setMoving = movingState[ 1 ];
		// The same per-candidate counts, readable synchronously: two clicks in one task (a
		// keyboard repeat, a double click) both run before React re-renders the
		// bar disabled, so the guard in requestMove() reads this instead.
		var movingRef = useRef( {} );
		// Whether each application's latest move came from a card dropped on
		// a column (app id -> true), for the conflict copy.
		var dragMoveRef = useRef( {} );

		function pushDrawerStage( appId, application, fallbackStageId, timeline ) {
			var stageId = application && application.stage_id ? application.stage_id : fallbackStageId;
			if ( drawerIdRef.current !== appId || ! stageId ) {
				return;
			}
			drawerStageSeqRef.current += 1;
			setDrawerKnownStage( {
				id: appId,
				stageId: stageId,
				// A move into a won/lost stage changes the status too.
				status: application && application.status ? application.status : '',
				// The row's stage version (and change time), so the drawer keeps
				// whichever of this and its own GET is newer (see withKnownStage()).
				stageVersion: application ? application.stage_version : undefined,
				updatedAt: application && application.updated_at ? String( application.updated_at ) : '',
				// The Activity rows the move wrote. POST /move answers with the
				// whole drawer payload (ApplicationsController::move() returns
				// show()); passing on only the stage left the Activity tab
				// saying "No activity yet" until a reload. Absent (a conflict's
				// fresh GET is pushed with its application only) leaves the
				// drawer's timeline as it is.
				timeline: timeline,
				seq: drawerStageSeqRef.current,
			} );
		}

		function markMoving( appId, on ) {
			var count = ( movingRef.current[ appId ] || 0 ) + ( on ? 1 : -1 );
			if ( count > 0 ) {
				movingRef.current[ appId ] = count;
			} else {
				delete movingRef.current[ appId ];
			}
			// The ref is the source of truth; the state is a copy of it, so the
			// last call in a batch leaves the newest counts.
			setMoving( Object.assign( {}, movingRef.current ) );
		}

		// Each card's newest server-known stage ({ v, at, stageId, status },
		// by app id), judged by the same stageVerdict() as the drawer. A card
		// shows it unless this tab's own move of that card is in flight (the
		// optimistic stage stays until the move answers).
		var cardStageRef = useRef( {} );
		// Record a server read of a card's stage when it is newer than the
		// record (or nothing is recorded). True when it was taken.
		function takeCardStage( row ) {
			var cur = cardStageRef.current[ row.id ];
			var verdict = cur ? stageVerdict( stageFacts( row ), cur ) : 'take';
			if ( 'take' === verdict || null === verdict ) {
				cardStageRef.current[ row.id ] = stageFacts( row );
				return true;
			}
			return false;
		}
		// Put a card at its recorded stage, unless a move of it is in flight.
		function settleCard( id ) {
			var rec = cardStageRef.current[ id ];
			if ( ! rec || movingRef.current[ id ] ) { return; }
			setApps( function ( cur ) {
				return ( cur || [] ).map( function ( a ) {
					return a.id === id && ( a.stage_id !== rec.stageId || ( rec.status && a.status !== rec.status ) ) ? Object.assign( {}, a, { stage_id: rec.stageId, status: rec.status || a.status } ) : a;
				} );
			} );
		}
		// Each card's newest name and email ({ key, at }, by app id), judged
		// by detailsVerdict().
		var cardDetailsRef = useRef( {} );
		function takeCardDetails( row ) {
			var cur = cardDetailsRef.current[ row.id ];
			if ( cur && 'take' !== detailsVerdict( { key: row.details_key, at: row.updated_at }, cur ) ) {
				return false;
			}
			cardDetailsRef.current[ row.id ] = { key: row.details_key, at: row.updated_at ? String( row.updated_at ) : '' };
			return true;
		}

		// A fresh server payload for ONE card: this tab's own successful move
		// (onApplied below) or a conflict's fresh GET (handleMoveConflict).
		// The card goes to the newest stage known for it, which may be a
		// teammate's that arrived while this tab's move was in flight.
		function reconcileApp( application ) {
			if ( ! application ) { return; }
			takeCardStage( application );
			settleCard( application.id );
			if ( undefined !== application.candidate_name && takeCardDetails( application ) ) {
				setApps( function ( cur ) {
					return ( cur || [] ).map( function ( a ) {
						// The initials follow the name (Monogram is built from it);
						// a card that took a new name kept the old initials.
						return a.id === application.id ? Object.assign( {}, a, {
							candidate_name: application.candidate_name,
							email: undefined !== application.email ? application.email : a.email,
							monogram: undefined !== application.monogram ? application.monogram : a.monogram,
						} ) : a;
					} );
				} );
			}
		}

		var moveFlow = useMoveFlow( stages, {
			onOptimistic: function ( appId, stageId ) {
				markMoving( appId, true );
				// Update the stage AND lift the card to the front of the list so it
				// lands at the TOP of its new column (columns render in list order).
				// Transient like the highlight — reverts to date order on reload.
				setApps( function ( cur ) {
					var moved = null;
					var rest = ( cur || [] ).filter( function ( a ) {
						if ( a.id === appId ) {
							moved = Object.assign( {}, a, { stage_id: stageId } );
							return false;
						}
						return true;
					} );
					return moved ? [ moved ].concat( rest ) : ( cur || [] );
				} );
			},
			onApplied: function ( res, appId, stageId ) {
				markDirty();
				markMoving( appId, false );
				reconcileApp( res.application );
				pushDrawerStage( appId, res && res.application, stageId, res && Array.isArray( res.timeline ) ? res.timeline : undefined );
				// Mark the confirmed move so the card highlights and the open
				// drawer (if it's this app) shows the "Moved to <stage>" confirm.
				var st = ( stages || [] ).filter( function ( s ) { return s.id === stageId; } )[ 0 ];
				setRecentlyMoved( { id: appId, stageId: stageId, stageName: st ? st.name : '' } );
				// A fresh confirmed move (e.g. a successful "Move anyway" retry)
				// supersedes any conflict banner still showing for this app.
				setDrawerConflict( function ( cur ) { return cur && cur.appId === appId ? null : cur; } );
			},
			onError: function ( err, appId, prevStageId, stageId, status ) {
				markMoving( appId, false );
				if ( err && err.conflict ) {
					// The conflict carries the server's fresh GET of the app: the
					// open drawer adopts its stage, so the user's next drawer
					// move (or "Move anyway") starts from the truth, not from
					// the stage that just 409ed.
					var conflictCurrent = err.conflict.current && err.conflict.current.application;
					if ( conflictCurrent ) {
						pushDrawerStage( appId, conflictCurrent );
					}
					handleMoveConflict( err, appId, stageId, {
						stages: stages,
						reconcile: reconcileApp,
						isDrawerOpen: function ( id ) { return drawerIdRef.current === id; },
						setDrawerConflict: setDrawerConflict,
						// A "Move anyway" retry is a click, not a drag.
						requestMove: function ( id ) {
							dragMoveRef.current[ id ] = false;
							return moveFlow.requestMove.apply( null, arguments );
						},
						fromDrag: !! dragMoveRef.current[ appId ],
						refresh: load,
					} );
					return;
				}

				// Back to the newest stage known for it (a teammate's live row may
				// have moved it while this move was out), else where it was.
				if ( cardStageRef.current[ appId ] ) {
					settleCard( appId );
				} else {
					setApps( function ( cur ) {
						return ( cur || [] ).map( function ( a ) {
							return a.id === appId ? Object.assign( {}, a, { stage_id: prevStageId } ) : a;
						} );
					} );
				}

				if ( err && err.sessionExpired ) {
					sessionExpiredToast();
					return;
				}

				shared.ui.toast( {
					id: 'vakanssi-move-error-' + appId,
					tone: 'error',
					message: __( 'Could not move that candidate.', 'vakanssi' ),
					// Decided again from the card as it is now (a Reopen in the
					// drawer since the failure updates it); the status the failed
					// move was decided on only when the card is not loaded.
					actions: [ { label: __( 'Try again', 'vakanssi' ), onClick: function () { requestMove( appId, stageId, undefined, undefined, status ); } } ],
				} );
			},
		} );

		var searchState = useState( '' );
		var search = searchState[ 0 ];
		var setSearch = searchState[ 1 ];

		var showClosedState = useState( function () {
			// Private-mode/storage-disabled browsers throw on access: degrade to
			// the default (closed stages visible) rather than breaking the board.
			try {
				return window.localStorage.getItem( 'vakanssiShowClosed' ) !== '0';
			} catch ( e ) {
				return true;
			}
		} );
		var showClosed = showClosedState[ 0 ];
		var setShowClosed = showClosedState[ 1 ];

		function toggleShowClosed( value ) {
			setShowClosed( value );
			try {
				window.localStorage.setItem( 'vakanssiShowClosed', value ? '1' : '0' );
			} catch ( e ) {
				// Ignore: nothing to persist to.
			}
		}

		// The Board knows the app's current stage + name from its own `apps`
		// state; the hook only needs those two facts to run the shared
		// request/confirm flow (it owns stage-type prompting + the confirm
		// modal internally). This is also `Profile`'s `onMove` prop, so it
		// doubles as the drawer stage bar's move handler — that call site
		// passes its OWN known prevStageId as the 3rd arg (the drawer's last
		// GET may know the app better than this board's local array does,
		// e.g. reached via a deep link); drag-drop (Column's onMove) never
		// passes a 3rd arg, so it keeps using this array lookup as before.
		function requestMove( appId, stageId, drawerPrevStageId, drawerStatus, fallbackStatus, fromDrag ) {
			// A drawer move while the previous move of the same app is still in
			// flight would send the pre-move stage as its precondition and 409
			// against the user's own first move. The bar is disabled for it
			// too; this catches clicks that land before that re-render.
			if ( undefined !== drawerPrevStageId && movingRef.current[ appId ] ) {
				return;
			}
			var app = ( apps || [] ).filter( function ( a ) { return a.id === appId; } )[ 0 ];
			// The drawer's own value wins when supplied; otherwise fall back to
			// this board's local array lookup (undefined when the app isn't
			// hydrated locally either, meaning "no precondition").
			var prevStageId = app ? app.stage_id : undefined;
			if ( undefined !== drawerPrevStageId ) {
				prevStageId = drawerPrevStageId;
			}
			// The drawer's status wins for the same reason its stage does.
			// Otherwise the card as it is NOW: read through appsRef, because a
			// toast's "Try again" calls a copy of this function from the render
			// that raised it, whose `apps` predates any Reopen since.
			var liveApp = ( appsRef.current || [] ).filter( function ( a ) { return a.id === appId; } )[ 0 ] || app;
			var status = liveApp ? liveApp.status : fallbackStatus;
			if ( undefined !== drawerStatus ) {
				status = drawerStatus;
			}
			// Only a dropped card says "while you were dragging" if it 409s.
			dragMoveRef.current[ appId ] = !! fromDrag;
			moveFlow.requestMove( appId, stageId, prevStageId, app && app.candidate_name ? app.candidate_name : undefined, undefined, status );
		}

		// D3: clears an app's is_new marker in board state. Called from the
		// drawer's onViewed callback — fired only after the drawer's own GET
		// (which is what actually marks the application viewed server-side,
		// via ViewTracker) succeeds — never optimistically at open-time, so a
		// failed GET can't leave the client dot cleared while the server still
		// has it unviewed.
		function markViewed( id ) {
			setApps( function ( cur ) {
				return ( cur || [] ).map( function ( x ) {
					return x.id === id ? Object.assign( {}, x, { is_new: false } ) : x;
				} );
			} );
		}

		function openCard( a ) {
			// Opening a *different* application clears the previous "just moved"
			// highlight (the user's "open another app" clear rule) and any
			// conflict banner, which likewise only ever applies to the app it
			// was raised for.
			if ( recentlyMoved && recentlyMoved.id !== a.id ) {
				setRecentlyMoved( null );
			}
			if ( drawerConflict && drawerConflict.appId !== a.id ) {
				setDrawerConflict( null );
			}
			drawerIdRef.current = a.id;
			// Anchor the prev/next sequence to the column this was opened from, not
			// to the application's live stage. The board keeps the drawer open after
			// a move, so the real loop is open, read, move, next: reading the live
			// stage would make Next start walking the Rejected column the moment you
			// reject someone. navIndexRef keeps the place when the card leaves the
			// anchor column for exactly that reason.
			navIndexRef.current = -1;
			setDrawer( Object.assign( {}, a, { navStageId: a.stage_id || 0 } ) );
		}

		// Deep link: ?open=<id> auto-opens that candidate's drawer once, so a List-view
		// row can hand off to the board's single drawer implementation.
		var consumedState = useState( false );
		var consumed = consumedState[ 0 ];
		var setConsumed = consumedState[ 1 ];

		var openId = ( function () {
			var m = window.location.search.match( /[?&]open=(\d+)/ );
			return m ? parseInt( m[ 1 ], 10 ) : 0;
		}() );

		useEffect( function () {
			if ( ! consumed && openId && apps ) {
				var found = ( apps || [] ).filter( function ( a ) { return a.id === openId; } )[ 0 ];
				openCard( found || { id: openId, candidate_name: '' } );
				setConsumed( true );
			}
		}, [ apps ] );

		// D1: fetch one page of applications, resolving to the parsed items plus
		// the totals read off the raw response headers (X-WP-Total /
		// X-WP-TotalPages — `wp.apiFetch`'s default parsing would discard
		// these, hence `apiRaw`).
		function fetchAppsPage( forJobId, page ) {
			return apiRaw( 'applications?job=' + forJobId + '&per_page=100&page=' + page )
				.then( function ( response ) {
					return response.json().then( function ( items ) {
						return {
							items: items,
							total: parseInt( response.headers.get( 'X-WP-Total' ), 10 ) || items.length,
							totalPages: parseInt( response.headers.get( 'X-WP-TotalPages' ), 10 ) || 1,
						};
					} );
				} );
		}

		function load( quiet ) {
			if ( ! quiet ) {
				setApps( null );
			}
			setPageNotice( '' );
			setLoadError( false );
			loadSeqRef.current += 1;
			var mySeq = loadSeqRef.current;
			var myJobId = jobId;

			// Guards every async continuation below: if the user switches jobs
			// (or search triggers a fresh load — it doesn't today, but jobId is
			// the only load() dependency) mid-hydration, loadSeqRef has moved on
			// and every callback from this call becomes a no-op instead of
			// clobbering the newer load's state.
			function stillCurrent() {
				return mySeq === loadSeqRef.current;
			}

			function announceTruncation( loaded, total, failed ) {
				if ( ! stillCurrent() || total <= loaded ) {
					return;
				}
				// A volume cap and a mid-hydration fetch failure are different
				// situations — say which one actually happened.
				setPageNotice( failed
					? sprintf(
						/* translators: 1: number of applications loaded, 2: total number of applications. */
						__( 'Loaded %1$s of %2$s applications; the rest could not be fetched. Reload the page to try again.', 'vakanssi' ),
						loaded,
						total
					)
					: sprintf(
						/* translators: 1: number of applications loaded, 2: total number of applications. */
						__( 'Showing the first %1$s of %2$s applications; filter by job to narrow the board.', 'vakanssi' ),
						loaded,
						total
					) );
			}

			// D2: previously had no .catch at all — an unhandled rejection here
			// (auth/network/500) left `stages` empty and rendered zero columns,
			// with no indication anything had gone wrong.
			api( 'stages?job=' + myJobId ).then( function ( rows ) {
				// Same stale-response guard as the apps chain: a slow response for
				// a job the user has already switched away from must not replace
				// the current job's columns.
				if ( stillCurrent() ) { setStages( rows ); }
			} ).catch( function () {
				// A quiet background refresh (loadQuiet(), from the focus-revalidation
				// listener below) must never blank a board that is already showing
				// real data over a transient failure - only surface the full error
				// state when there was nothing good on screen to protect in the first
				// place, same as every foreground load (mount, job switch, explicit
				// "Try again"/"Refresh board") already does.
				if ( stillCurrent() && ( ! quiet || null === appsRef.current ) ) { setLoadError( true ); }
			} );

			// Page 1 renders immediately so the board stays fast; pages 2..N (up
			// to MAX_LOAD_PAGES) then hydrate sequentially and append.
			// The cards a page puts on screen are that page's reads, each
			// judged against the newest stage and name already known for it: a
			// load that read a card before this tab's (or a teammate's) newer
			// write landed must not put the older stage or name back, and a card
			// whose move is in flight keeps the stage it was dropped on.
			function noteCardStages( items ) {
				var shown = {};
				( appsRef.current || [] ).forEach( function ( a ) { shown[ a.id ] = a; } );
				return items.map( function ( a ) {
					takeCardStage( a );
					var patch = {};
					var rec = cardStageRef.current[ a.id ];
					if ( movingRef.current[ a.id ] && shown[ a.id ] ) {
						patch.stage_id = shown[ a.id ].stage_id;
					} else if ( rec && ( rec.stageId !== a.stage_id || ( rec.status && rec.status !== a.status ) ) ) {
						patch.stage_id = rec.stageId;
						patch.status = rec.status || a.status;
					}
					if ( ! takeCardDetails( a ) && shown[ a.id ] ) {
						patch.candidate_name = shown[ a.id ].candidate_name;
						patch.email = shown[ a.id ].email;
						patch.monogram = shown[ a.id ].monogram;
					}
					return Object.keys( patch ).length ? Object.assign( {}, a, patch ) : a;
				} );
			}
			fetchAppsPage( myJobId, 1 )
				.then( function ( first ) {
					if ( ! stillCurrent() ) { return; }
					lastLoadRef.current = Date.now();
					var firstItems = noteCardStages( first.items );
					setApps( firstItems );
					ratingHostRef.current.newEpoch();
					takeLoadedRatings( first.items );

					var loaded = first.items.length;
					// Ids this load has already added, so a row a later page
					// repeats is neither shown twice nor counted twice in the
					// "Loaded N of M" notice.
					var loadedIds = {};
					first.items.forEach( function ( a ) { loadedIds[ a.id ] = true; } );
					var pagesToLoad = Math.min( first.totalPages, MAX_LOAD_PAGES );
					var chain = Promise.resolve();
					for ( var page = 2; page <= pagesToLoad; page++ ) {
						( function ( p ) {
							chain = chain.then( function () {
								if ( ! stillCurrent() ) { return null; }
								return fetchAppsPage( myJobId, p ).then( function ( res ) {
									if ( ! stillCurrent() ) { return; }
									// Pages are read one after another, newest
									// first: an application that arrives in
									// between pushes the list down, so this
									// page can start with cards already shown.
									// Keep the first copy of each, and count
									// only the rows this page adds.
									var fresh = res.items.filter( function ( a ) {
										if ( loadedIds[ a.id ] ) { return false; }
										loadedIds[ a.id ] = true;
										return true;
									} );
									loaded += fresh.length;
									fresh = noteCardStages( fresh );
									setApps( function ( cur ) {
										var seen = {};
										( cur || [] ).forEach( function ( a ) { seen[ a.id ] = true; } );
										return ( cur || [] ).concat( fresh.filter( function ( a ) {
											if ( seen[ a.id ] ) { return false; }
											seen[ a.id ] = true;
											return true;
										} ) );
									} );
									takeLoadedRatings( fresh );
								} );
							} );
						}( page ) );
					}

					return chain
						.then( function () { announceTruncation( loaded, first.total ); } )
						.catch( function () {
							// A later page failed: keep what already rendered (page 1
							// succeeded) rather than discarding it, but be honest
							// that the board is showing fewer than the true total.
							announceTruncation( loaded, first.total, true );
						} );
				} )
				.catch( function () {
					// D2: a real failure (auth/network/500) is NOT "no candidates" —
					// faking an empty collection here made every failure mode
					// indistinguishable from a genuinely empty board.
					if ( stillCurrent() && ( ! quiet || null === appsRef.current ) ) { setLoadError( true ); }
				} );
		}

		// A background-tab refresh (see the visibilitychange effect below) that
		// skips load()'s setApps(null) spinner reset, so returning to a stale
		// tab updates the board without blanking it first.
		function loadQuiet() {
			load( true );
		}

		useEffect( load, [ jobId ] );

		// Tracks whether a card drag is in progress (see dragActiveRef above).
		// Both events bubble to the document, so this needs no prop threading
		// through Column/Card; dragend is the only event guaranteed to fire once
		// a drag ends, whether it was dropped on a valid column or cancelled.
		useEffect( function () {
			function onDragStart() { dragActiveRef.current = true; }
			function onDragEnd() {
				dragActiveRef.current = false;
			}
			document.addEventListener( 'dragstart', onDragStart );
			document.addEventListener( 'dragend', onDragEnd );
			return function () {
				document.removeEventListener( 'dragstart', onDragStart );
				document.removeEventListener( 'dragend', onDragEnd );
			};
			// eslint-disable-next-line react-hooks/exhaustive-deps -- registered once for the component's lifetime; the handlers read refs only.
		}, [] );

		// Focus-revalidation: a background tab can silently drift (teammates keep
		// moving/assigning/scheduling while this tab is hidden). On return to the
		// tab, if the last successful load is stale (over 5 minutes), nothing is
		// mid-edit (no open drawer) and no card is mid-drag, quietly refresh so
		// the board does not show minutes-old data. drawerIdRef/dragActiveRef/
		// lastLoadRef are refs (stable identity), read live regardless of when
		// this effect last ran, so only `jobId` needs to be a real dependency -
		// re-subscribing when the job filter changes gives onVisibilityChange a
		// closure over loadQuiet()/load() that reads the CURRENT filter.
		// `loadQuiet` itself isn't listed: like every function declared in this
		// component body it's a fresh closure every render (not useCallback-
		// memoised), so exhaustive-deps would otherwise force a re-subscribe on
		// EVERY render rather than only on a real jobId change - a strictly
		// worse trade for a cheap-but-not-free browser API call, hence the
		// explicit, scoped opt-out below rather than satisfying the rule.
		useEffect( function () {
			function onVisibilityChange() {
				if ( 'visible' !== document.visibilityState ) {
					return;
				}
				var STALE_MS = 5 * 60 * 1000;
				if ( Date.now() - lastLoadRef.current <= STALE_MS ) {
					return;
				}
				if ( drawerIdRef.current || dragActiveRef.current ) {
					return;
				}
				loadQuiet();
			}
			document.addEventListener( 'visibilitychange', onVisibilityChange );
			return function () {
				document.removeEventListener( 'visibilitychange', onVisibilityChange );
			};
			// eslint-disable-next-line react-hooks/exhaustive-deps -- loadQuiet is a fresh closure every render (see comment above); only jobId should re-subscribe.
		}, [ jobId ] );

		function firstStageId() {
			return stages.length ? stages[ 0 ].id : 0;
		}

		/**
		 * A stage's display name, or '' when it is unknown.
		 *
		 * @param {number} stageId Stage id.
		 * @return {string} Stage name.
		 */
		function stageName( stageId ) {
			for ( var i = 0; i < stages.length; i++ ) {
				if ( stages[ i ].id === stageId ) { return stages[ i ].name || ''; }
			}
			return '';
		}

		/**
		 * Which column an application renders in.
		 *
		 * Extracted so the prev/next sequence and the rendered columns share one
		 * rule: an unknown or missing stage falls into the first column, and if the
		 * two ever disagreed about that, Next would step to a card the operator
		 * cannot see.
		 *
		 * @param {number} stageId Raw stage id off the application.
		 * @return {number} The stage id whose column it renders in.
		 */
		function stageBucketId( stageId ) {
			return stageId && stages.some( function ( st ) { return st.id === stageId; } ) ? stageId : firstStageId();
		}

		var jobOptions = [ el( 'option', { key: 'all', value: 0 }, __( 'All jobs', 'vakanssi' ) ) ].concat(
			settings.jobs.map( function ( j ) {
				return el( 'option', { key: j.id, value: j.id }, j.label || j.title );
			} )
		);
		var jobSelect = el(
			'select',
			{ id: 'vakanssi-job-filter', value: jobId, onChange: function ( e ) { setJobId( parseInt( e.target.value, 10 ) ); } },
			jobOptions
		);

		// "Publish a job" only when there is genuinely nothing to show: no job
		// in the selector AND no application loaded. The selector lists
		// published (and sample) jobs only, so a real application whose job was
		// unpublished, drafted or deleted (sample removal keeps such a job as a
		// draft) used to vanish behind this message while the list view and
		// the menu badge both counted it. While the first load is in flight
		// (apps null) or failed, the board renders and says so itself.
		if ( ! settings.jobs.length && Array.isArray( apps ) && ! apps.length ) {
			return el( 'p', null, __( 'Publish a job to start receiving applications.', 'vakanssi' ) );
		}

		// Search filters the apps that feed the columns (and therefore their
		// counts) but never the deep-link lookup above, which must still find a
		// candidate even while a search narrows the board.
		var needle = search.trim().toLowerCase();
		var visibleApps = needle
			? ( apps || [] ).filter( function ( a ) {
				var name = ( a.candidate_name || '' ).toLowerCase();
				var email = ( a.email || '' ).toLowerCase();
				return -1 !== name.indexOf( needle ) || -1 !== email.indexOf( needle );
			} )
			: ( apps || [] );

		var appsByStage = {};
		visibleApps.forEach( function ( a ) {
			( appsByStage[ stageBucketId( a.stage_id ) ] = appsByStage[ stageBucketId( a.stage_id ) ] || [] ).push( a );
		} );

		// ---- prev/next sequence -------------------------------------------------
		// Column-local, deliberately. The flat `apps` array is date-ordered ACROSS
		// stages, so stepping it would throw the operator sideways between columns
		// with no visual continuity; within a column the array order IS the order
		// they see, and it already respects the search filter because appsByStage
		// is built from visibleApps. "Next" therefore means the next application in
		// this column, which is the triage job: 50 new applications, 20 minutes.
		//
		// A stub drawer (deep link, or an application the board has not loaded) has
		// no navStageId, so it gets no sequence at all and the control hides.
		var navList = ( drawer && drawer.navStageId ) ? ( appsByStage[ stageBucketId( drawer.navStageId ) ] || [] ) : [];
		var navLiveIdx = drawer ? navList.findIndex( function ( a ) { return a.id === drawer.id; } ) : -1;
		if ( navLiveIdx >= 0 ) {
			navIndexRef.current = navLiveIdx;
		}
		var navCursor = navLiveIdx >= 0 ? navLiveIdx : navIndexRef.current;
		// Still in the column: step off the live index. Moved out of it: the index
		// it used to hold now contains its successor, so that IS next.
		var navPrevApp = ( navCursor > 0 ) ? navList[ navCursor - 1 ] : null;
		var navNextApp = navList[ navLiveIdx >= 0 ? navCursor + 1 : navCursor ] || null;
		// Only claim a position while we genuinely have one. Once the card has left
		// its anchor column there is no honest "3 of 27" to show, but hiding the
		// counter left the arrows stepping a column nothing named (a rejected
		// candidate's "2 of 3" simply vanished). So a card that has MOVED to
		// another column gets `left`: how many are still in the column the
		// arrows walk ("2 left in New"). A card that is merely hidden by the
		// search filter is not "moved", and keeps no counter, as before.
		// While the open candidate's own move is waiting for the server, the
		// board already shows the card in its new column but the drawer's stage
		// bar still shows the old stage, so the counter claims nothing
		// (`pending`) until the answer. The arrows are unaffected.
		var navAnchorId = ( drawer && drawer.navStageId ) ? stageBucketId( drawer.navStageId ) : 0;
		var navMovedOut = !! navAnchorId && navLiveIdx < 0 && ( apps || [] ).some( function ( a ) {
			return a.id === drawer.id && stageBucketId( a.stage_id ) !== navAnchorId;
		} );
		var navPosition = null;
		if ( navLiveIdx >= 0 && navList.length > 1 ) {
			navPosition = { index: navLiveIdx + 1, total: navList.length, stage: stageName( navAnchorId ) };
		} else if ( navMovedOut ) {
			navPosition = { left: navList.length, stage: stageName( navAnchorId ) };
		}
		if ( navPosition && moving[ drawer.id ] ) {
			navPosition = { pending: true };
		}

		// Every stage always renders; closed (won/lost) stages collapse to a narrow
		// strip when "Expand closed stages" is off. Counts include every stage, so
		// the "N shown" chip reflects the true total — never a filtered-down number
		// that looks like missing applications.
		var shown = stages.reduce( function ( n, s ) { return n + ( ( appsByStage[ s.id ] || [] ).length ); }, 0 );

		return el(
			Fragment,
			null,
			el( 'div', { className: 'vakanssi-filterbar' },
					el( 'div', { className: 'vakanssi-searchwrap' },
						searchIcon(),
						el( 'label', { htmlFor: 'vakanssi-board-search', className: 'screen-reader-text' }, __( 'Search candidates', 'vakanssi' ) ),
						el( 'input', {
							id: 'vakanssi-board-search',
							type: 'search',
							className: 'vakanssi-search',
							placeholder: __( 'Search name or email\u2026', 'vakanssi' ),
							value: search,
							onChange: function ( e ) { setSearch( e.target.value ); },
						} ),
						search
							? el( 'button', { type: 'button', className: 'vakanssi-search-clear', 'aria-label': __( 'Clear search', 'vakanssi' ), onClick: function () { setSearch( '' ); } }, '\u00d7' )
							: null
					),
					el( 'div', { className: 'vakanssi-filter-job' },
						el( 'label', { htmlFor: 'vakanssi-job-filter' }, __( 'Job', 'vakanssi' ) ),
						jobSelect
					),
					el( 'div', { className: 'vakanssi-filter-end' },
						el( 'label', { className: 'vakanssi-show-closed' },
							el( 'input', { type: 'checkbox', checked: showClosed, onChange: function ( e ) { toggleShowClosed( e.target.checked ); } } ),
							__( 'Expand closed stages', 'vakanssi' )
						),
						el( 'span', { className: 'vakanssi-result-count' }, sprintf( /* translators: %d: number of candidates shown. */ __( '%d shown', 'vakanssi' ), shown ) )
					)
				),
			// Move failures/conflicts now surface as a toast or drawer banner
			// (useMoveFlow's onError → handleMoveConflict, wired above) instead
			// of this inline notice — kept only for the D1 page-truncation
			// notice below, which is unrelated to moves.
			pageNotice
				? el( 'div', { className: 'notice notice-warning', role: 'status' },
					el( 'p', null, pageNotice ),
					el( 'button', { type: 'button', className: 'notice-dismiss', onClick: function () { setPageNotice( '' ); } },
						el( 'span', { className: 'screen-reader-text' }, __( 'Dismiss this notice.', 'vakanssi' ) )
					)
				)
				: null,
			loadError
				? el( 'div', { className: 'vakanssi-board-error', role: 'alert' },
					el( 'p', null, __( 'Could not load the board. Check your connection and try again.', 'vakanssi' ) ),
					el( Button, { variant: 'secondary', isSmall: true, onClick: load }, __( 'Try again', 'vakanssi' ) )
				)
				: null === apps
					? el( 'div', { className: 'vakanssi-board-loading' }, el( Spinner, null ) )
					: ( needle && 0 === shown )
						? el( 'div', { className: 'vakanssi-board-empty' }, sprintf( /* translators: %s: search term. */ __( 'No matches for \u201c%s\u201d.', 'vakanssi' ), search.trim() ) )
						: el(
							'div',
							{ className: 'vakanssi-board' },
							stages.map( function ( s ) {
								var isClosed = 'open' !== s.type;
								var columnProps = { key: s.id, stage: s, apps: appsByStage[ s.id ] || [], ratingOf: ratingHostRef.current.ratingOf, onMove: function ( id, stageId ) { requestMove( id, stageId, undefined, undefined, undefined, true ); }, onOpen: openCard, movedId: recentlyMoved ? recentlyMoved.id : 0, collapsed: isClosed && ! showClosed, onExpand: function () { toggleShowClosed( true ); } };
								return el( Column, columnProps );
							} )
						),
			drawer
				? el( Profile, {
					// The move confirm renders inside the drawer while it is open
					// (see hostModal in Profile); as a sibling it closed the drawer.
					hostModal: moveFlow.confirmModal,
					id: drawer.id,
					title: drawer.candidate_name,
					stages: stages,
					onMove: requestMove,
					// Step through the anchor column. The host owns what "opening"
					// means, so these are thunks, not ids: openCard() re-stamps the
					// anchor and hands Profile the full record, which keeps the modal
					// title and stage bar right from the first frame.
					onPrev: navPrevApp ? function () { openCard( navPrevApp ); } : null,
					onNext: navNextApp ? function () { openCard( navNextApp ); } : null,
					navPrevName: navPrevApp ? ( navPrevApp.candidate_name || '' ) : '',
					navNextName: navNextApp ? ( navNextApp.candidate_name || '' ) : '',
					navPosition: navPosition,
					onClose: function () {
						drawerIdRef.current = 0;
						setDrawer( null );
						setDrawerConflict( null );
					},
					// Drop the deleted card from the board and close the drawer.
					// The card always goes: the application really is gone. The
					// drawer only closes when the id being reported is the one it
					// still has open — a DELETE that resolves after the operator
					// stepped to the next candidate must not shut the drawer on
					// somebody else's record.
					onDeleted: function ( id ) {
						markDirty();
						setApps( function ( cur ) {
							return ( cur || [] ).filter( function ( a ) { return a.id !== id; } );
						} );
						if ( drawerIdRef.current !== id ) { return; }
						drawerIdRef.current = 0;
						setDrawer( null );
						setDrawerConflict( null );
					},
					// D3: clear the board's is_new marker only once the drawer's
					// own GET confirms the server marked it viewed.
					onViewed: function ( id, payload ) {
						markViewed( id );
						// The drawer's GET is a server read of this card too.
						if ( payload && payload.application && payload.application.id === id ) {
							reconcileApp( payload.application );
						}
					},
					// When this open app was just moved, tell the drawer so its stage
					// bar reflects the new stage and it shows the "Moved to <stage>"
					// confirmation (fed from the confirmed move, not optimistically).
					movedStageId: ( recentlyMoved && recentlyMoved.id === drawer.id ) ? recentlyMoved.stageId : 0,
					movedStageName: ( recentlyMoved && recentlyMoved.id === drawer.id ) ? recentlyMoved.stageName : '',
					// The server-known stage of THIS open app and whether its move
					// is in flight (see pushDrawerStage / markMoving).
					knownStage: ( drawerKnownStage && drawerKnownStage.id === drawer.id ) ? drawerKnownStage : null,
					moveInFlight: !! moving[ drawer.id ],
					// A stale-move conflict banner, but only if it's for THIS open
					// app (belt-and-suspenders: handleMoveConflict already gates on
					// isDrawerOpen before setting it, so this should always agree).
					drawerConflict: ( drawerConflict && drawerConflict.appId === drawer.id ) ? drawerConflict : null,
						onOpenRelated: function ( id ) {
							// Switch the drawer to one of the person's other
							// applications (the "Candidate history" bridge). Same
							// person, so keep the title; the new id re-fetches.
							openCard( { id: id, candidate_name: drawer && drawer.candidate_name ? drawer.candidate_name : '' } );
						},
					// A Reopen / Withdraw in the drawer changes the card's status:
					// the next drag decides the email prompt from it.
					onStatusChanged: function ( id, status ) {
						setApps( function ( cur ) {
							return ( cur || [] ).map( function ( a ) {
								return a.id === id ? Object.assign( {}, a, { status: status } ) : a;
							} );
						} );
					},
					// Every rating the drawer learns (a save's answer, a 409's
					// current row, its own GET) reaches the card through
					// takeRating() with this host. Not marked as a recent local
					// write: the delta feed's copy of this user's own rating
					// goes through takeRating() too, which keeps the newest one,
					// and a 409 wrote nothing.
					ratingHost: ratingHostRef.current,
					// Keep the board card in sync when contact details are edited
					// in the drawer, or a details 409's row is adopted (name/email
					// drive the card + search).
					onEdited: function ( payload ) {
						if ( ! payload || ! payload.application ) {
							return;
						}
						markDirty();
						// The card's stage, name and email, each only when newer
						// than what the card has (a teammate's newer one stays):
						// a save's answer, or the row a details 409 carried when
						// "Discard mine and load theirs" adopts it.
						reconcileApp( payload.application );
					},
				} )
				: null,
			drawer ? null : moveFlow.confirmModal
		);
	}

	/**
	 * The current job filter for the List view, read from the URL query arg
	 * (the list form is a plain GET, so this always matches whatever job
	 * filter produced the currently-rendered rows) — mirrors
	 * CandidatesListTable::current_job()'s own "0 = all jobs" default so the
	 * fetched stage map lines up with the stage names already painted into
	 * the row badges by the PHP table.
	 *
	 * @return {number} Job id, or 0 for "all jobs".
	 */
	function currentListJobId() {
		var m = window.location.search.match( /[?&]job=(\d+)/ );
		return m ? parseInt( m[ 1 ], 10 ) : 0;
	}

	/**
	 * Locate a candidate row via its bulk-action checkbox — the row's only id
	 * carrier (see CandidatesListTable::column_cb()) — and return its <tr>, or
	 * null when the row isn't (or is no longer) on the page.
	 *
	 * @param {number} appId Application id.
	 * @return {Element|null}
	 */
	function findListRow( appId ) {
		var input = document.querySelector( 'input[name="application[]"][value="' + appId + '"]' );
		return input ? input.closest( 'tr' ) : null;
	}

	/**
	 * Patch a List row's stage badge in place after a move — no reload. A
	 * no-op (never throws) when the row, badge, or stage can't be found.
	 *
	 * @param {number} appId   Application id.
	 * @param {number} stageId New stage id.
	 * @param {Array}  stages  Fetched stage list (id/name/color).
	 */
	function patchListStageBadge( appId, stageId, stages ) {
		var row = findListRow( appId );
		if ( ! row ) {
			return;
		}
		var badge = row.querySelector( '.vakanssi-stage-badge' );
		if ( ! badge ) {
			return;
		}
		var stage = ( stages || [] ).filter( function ( s ) { return s.id === stageId; } )[ 0 ];
		if ( ! stage ) {
			return;
		}
		badge.textContent = stage.name;
		badge.style.background = stage.color || '#29524c';
	}

	/**
	 * Patch a List row's name + email in place after a drawer edit — no
	 * reload. A no-op (never throws) when the row or its cells can't be found.
	 *
	 * @param {number}  appId Application id.
	 * @param {string}  name  New candidate name (may be '').
	 * @param {string}  email New email (may be '').
	 * @param {?Object} mono  The row's monogram { initials, bg, fg }; absent leaves the chip as it is.
	 */
	function patchListNameEmail( appId, name, email, mono ) {
		var row = findListRow( appId );
		if ( ! row ) {
			return;
		}
		var strong = row.querySelector( '.column-candidate strong' );
		if ( strong ) {
			strong.textContent = name || __( '(no name)', 'vakanssi' );
		}
		// The initials CandidatesListTable prints beside the name follow it,
		// as the board card's do.
		var chip = mono && mono.initials ? row.querySelector( '.column-candidate .vakanssi-monogram' ) : null;
		if ( chip ) {
			chip.textContent = mono.initials;
			chip.style.background = mono.bg || '';
			chip.style.color = mono.fg || '';
		}
		if ( email ) {
			var emailLink = row.querySelector( '.column-candidate a[href^="mailto:"]' );
			if ( emailLink ) {
				emailLink.textContent = email;
				emailLink.setAttribute( 'href', 'mailto:' + email );
			}
		}
	}

	/**
	 * Patch a List row's Rating cell in place after a drawer rating, in the
	 * same glyphs CandidatesListTable::column_rating() prints. A no-op when
	 * the row or cell is not on the page. The row keeps its place: a list
	 * sorted by rating re-sorts on the next page load.
	 *
	 * @param {number} appId  Application id.
	 * @param {number} rating Stored rating.
	 */
	function patchListRating( appId, rating ) {
		var row = findListRow( appId );
		var cell = row ? row.querySelector( '.column-rating' ) : null;
		if ( ! cell ) {
			return;
		}
		var n = ratingValue( rating );
		cell.textContent = n > 0 ? '★★★★'.slice( 0, n ) + '☆☆☆☆'.slice( n ) : '—';
	}

	/**
	 * Clear a List row's "new" mark once its drawer opens — the open itself
	 * marks it viewed server-side. No-op when the row isn't on the page.
	 *
	 * @param {number} appId Application id.
	 */
	function patchListRowViewed( appId ) {
		var row = findListRow( appId );
		if ( row ) {
			row.classList.remove( 'vakanssi-row--new' );
			// The spoken twin of the tint (CandidatesListTable::column_candidate()):
			// without this a screen reader keeps hearing "New, not yet viewed".
			row.querySelectorAll( '.vakanssi-row-new-label' ).forEach( function ( label ) {
				label.remove();
			} );
		}
	}

	/**
	 * Remove the `open=<id>` param from the address bar after the deep-linked
	 * drawer has been consumed, keeping every other query arg intact. WP core
	 * bakes the *entire current query string* into every sortable
	 * column-header link (`WP_List_Table::print_column_headers()`), so a
	 * stale `open=` left in the URL would otherwise get carried into the next
	 * header click (and into a manual refresh) and reopen the drawer. No-ops
	 * in environments without the history API.
	 *
	 * @return {void}
	 */
	/**
	 * The applications on screen, in the order the operator reads them.
	 *
	 * Enumerates the `open=` links rather than the bulk checkboxes: the person
	 * grouping (PeopleListTable) renders no `application[]` checkbox at all but
	 * does render one `open=` chip per application, so checkboxes would silently
	 * yield an empty sequence there. Each table emits exactly one `open=` per row,
	 * so there is nothing to de-duplicate.
	 *
	 * @return {Array} `[{ id, name }]` in DOM order.
	 */
	function listSequence() {
		var out = [];
		var links = document.querySelectorAll( '.wp-list-table tbody a[href*="open="]' );
		Array.prototype.forEach.call( links, function ( a ) {
			var m = ( a.getAttribute( 'href' ) || '' ).match( /[?&]open=(\d+)/ );
			if ( ! m ) { return; }
			// PHP's "(no name)" placeholder reads as no name, as the click
			// and deep-link paths read it, so a step onto an unnamed
			// candidate gets the generic labels rather than the placeholder.
			var name = listLinkName( a );
			out.push( { id: parseInt( m[ 1 ], 10 ), name: name !== __( '(no name)', 'vakanssi' ) ? name : '' } );
		} );
		return out;
	}

	/**
	 * The candidate's name for an `open=` link, as its row shows it: the row's
	 * Candidate cell (`.column-candidate strong`, which both list tables
	 * render), else the link's own text. In the flat list the link IS that
	 * name; in the person grouping it is a job chip ("Senior PHP Engineer" +
	 * stage), which named the drawer and the stepper after the job.
	 *
	 * @param {Element} link An `open=` link inside a list row.
	 * @return {string} The name as printed, "(no name)" included.
	 */
	function listLinkName( link ) {
		var row = link.closest( 'tr' );
		var cell = row ? row.querySelector( '.column-candidate strong' ) : null;
		return ( cell ? cell.textContent : link.textContent ).trim();
	}

	/**
	 * The candidate's name as the row on screen shows it, for a drawer opened
	 * without a click (the `?open=` deep link), read as listLinkName() reads
	 * it. PHP's "(no name)" placeholder reads as no name, as the click path
	 * does.
	 *
	 * @param {number} appId Application id.
	 * @return {string} The name, or '' when the row is not on this page.
	 */
	function listRowName( appId ) {
		var links = document.querySelectorAll( '.wp-list-table tbody a[href*="open="]' );
		for ( var i = 0; i < links.length; i++ ) {
			var m = ( links[ i ].getAttribute( 'href' ) || '' ).match( /[?&]open=(\d+)/ );
			if ( ! m || parseInt( m[ 1 ], 10 ) !== appId ) { continue; }
			var text = listLinkName( links[ i ] );
			return text && text !== __( '(no name)', 'vakanssi' ) ? text : '';
		}
		return '';
	}

	/**
	 * WP's own pagination link for the neighbouring page, carrying every active
	 * filter and sort already, plus a marker for which end to open.
	 *
	 * @param {string} which 'next' or 'prev'.
	 * @return {string} URL, or '' when there is no such page.
	 */
	function listPageBoundaryUrl( which ) {
		var link = document.querySelector( '.tablenav-pages a.' + which + '-page' );
		if ( ! link || ! link.href ) { return ''; }
		var join = -1 === link.href.indexOf( '?' ) ? '?' : '&';
		// A distinct param, never open=<sentinel>: `open` is parsed as \d+ in three
		// places and absint()ed server-side, so a non-numeric value there would be
		// invisible and would rot.
		return link.href + join + 'vakanssi_open=' + ( 'next' === which ? 'first' : 'last' );
	}

	function stripOpenParam() {
		if ( ! window.history || ! window.history.replaceState ) {
			return;
		}
		var search = window.location.search
			.replace( /([?&])open=\d+&?/, '$1' )
			.replace( /([?&])vakanssi_open=(first|last)&?/, '$1' )
			.replace( /[?&]$/, '' );
		window.history.replaceState( window.history.state, '', window.location.pathname + search + window.location.hash );
	}

	/**
	 * List-view drawer host: a small progressive-enhancement island (mounted
	 * only when InboxPage renders the list branch) that opens the same
	 * candidate Profile drawer the Board uses, over the list, without
	 * navigating away from it. Owns its own `useMoveFlow` — patch-on-response,
	 * no optimism, since there's no client-side apps array here to
	 * optimistically mutate — and live-patches the row DOM instead of
	 * re-fetching the page.
	 */
	function ListDrawerHost() {
		var openState = useState( null ); // null, or { id, name }.

		// The List's rating host (see createRatingHost()): a row's Rating
		// cell is repainted from its record whenever takeRating() takes one.
		// The rows are server HTML with no updated_at, so until something is
		// recorded the cell itself is what the screen showed.
		var listRatingHostRef = useRef( null );
		if ( ! listRatingHostRef.current ) {
			var listHost = createRatingHost( function ( id ) {
				var row = findListRow( id );
				var cell = row ? row.querySelector( '.column-rating' ) : null;
				return cell ? { rating: ( cell.textContent.match( /★/g ) || [] ).length, at: '' } : null;
			} );
			listHost.subscribe( function ( id ) {
				if ( undefined !== listHost.ratingOf( id ) ) {
					patchListRating( id, listHost.ratingOf( id ) );
				}
			} );
			listRatingHostRef.current = listHost;
		}

		// The last status this host learned per application: the List's rows
		// are server HTML, so this is its only client-side record of one.
		// Fed by the drawer (its moves and status changes) and by move
		// answers; read by the "Try again" retry, which has no drawer.
		var listStatusRef = useRef( {} );
		function rememberListStatus( id, status ) {
			if ( id && status ) {
				listStatusRef.current[ id ] = status;
			}
		}
		function listStatusOf( id, fallback ) {
			return listStatusRef.current[ id ] || fallback;
		}
		// Each row's newest server-known stage ({ v, at }) and name ({ key, at })
		// by app id, seeded from the row's own data-stage-version and
		// data-details-key (CandidatesListTable::column_cb()). A row is
		// patched only from something newer (stageVerdict(), detailsVerdict()),
		// so a stale answer or live row never puts an older badge or name back.
		var listStageRecRef = useRef( {} );
		var listDetailsRecRef = useRef( {} );
		function listRowData( id, attr ) {
			var input = document.querySelector( 'input[name="application[]"][value="' + id + '"]' );
			return input ? input.getAttribute( attr ) : null;
		}
		function listStageRec( id ) {
			if ( ! listStageRecRef.current[ id ] ) {
				var v = listRowData( id, 'data-stage-version' );
				listStageRecRef.current[ id ] = { v: null !== v && '' !== v ? parseInt( v, 10 ) : undefined, at: '' };
			}
			return listStageRecRef.current[ id ];
		}
		function listDetailsRec( id ) {
			if ( ! listDetailsRecRef.current[ id ] ) {
				var m = String( listRowData( id, 'data-details-key' ) || '' ).match( /^(\d+)\.(\d+)$/ );
				listDetailsRecRef.current[ id ] = { key: m ? [ parseInt( m[ 1 ], 10 ), parseInt( m[ 2 ], 10 ) ] : undefined, at: '' };
			}
			return listDetailsRecRef.current[ id ];
		}
		// Patch a row's stage badge and status from a server read when it is
		// newer than the row's record. True when taken.
		function listTakeStage( app, stageList ) {
			var verdict = stageVerdict( stageFacts( app ), listStageRec( app.id ) );
			if ( 'take' !== verdict && null !== verdict ) {
				return false;
			}
			listStageRecRef.current[ app.id ] = stageFacts( app );
			patchListStageBadge( app.id, app.stage_id, stageList );
			rememberListStatus( app.id, app.status );
			return true;
		}
		function listTakeDetails( app ) {
			if ( 'take' !== detailsVerdict( { key: app.details_key, at: app.updated_at }, listDetailsRec( app.id ) ) ) {
				return false;
			}
			listDetailsRecRef.current[ app.id ] = { key: app.details_key, at: app.updated_at ? String( app.updated_at ) : '' };
			patchListNameEmail( app.id, app.candidate_name, app.email, app.monogram );
			return true;
		}
		// The name each drawer move was made with, for the same retry: the
		// drawer is closed by then, and its prompt names the candidate the
		// way the board's does.
		var listNameRef = useRef( {} );
		function rememberListName( id, name ) {
			if ( id && name ) {
				listNameRef.current[ id ] = name;
			}
		}
		var openItem = openState[ 0 ];
		var setOpenItemState = openState[ 1 ];

		// Mirrors `openItem`'s id synchronously (a plain ref, not state) so an
		// async move-response callback can check "is the drawer STILL open on
		// this app" against the CURRENT value, the same staleness guard the
		// Board uses (see its drawerIdRef) — every setOpenItem() call below
		// routes through this wrapper so the ref can never drift out of sync.
		var openIdRef = useRef( 0 );
		// Same, for its name: read by onViewed, which can land after a rename.
		var openNameRef = useRef( '' );

		function setOpenItem( next ) {
			openIdRef.current = next ? next.id : 0;
			openNameRef.current = next ? next.name : '';
			setOpenItemState( next );
		}

		var stagesState = useState( [] );
		var stages = stagesState[ 0 ];
		var setStages = stagesState[ 1 ];

		// A stale-move conflict (409) banner for the CURRENTLY open drawer, or
		// null — { appId, message, actions }. See the Board's identical state
		// for the full explanation; mirrored here for the List drawer host.
		var drawerConflictState = useState( null );
		var drawerConflict = drawerConflictState[ 0 ];
		var setDrawerConflict = drawerConflictState[ 1 ];

		var jobId = currentListJobId();

		useEffect( function () {
			api( 'stages?job=' + jobId ).then( setStages ).catch( function () { setStages( [] ); } );
		}, [ jobId ] );

		// ---- prev/next sequence -------------------------------------------------
		// Read from the live DOM at render, not snapshotted at open time: rows are
		// server-rendered, so the table IS the source of truth, and the visible
		// order already carries whatever sort and filters are in effect.
		var listSeq = openItem ? listSequence() : [];
		var listIdx = openItem ? listSeq.findIndex( function ( r ) { return r.id === openItem.id; } ) : -1;
		var listPrevRow = listIdx > 0 ? listSeq[ listIdx - 1 ] : null;
		var listNextRow = ( listIdx >= 0 && listIdx < listSeq.length - 1 ) ? listSeq[ listIdx + 1 ] : null;
		// At a page edge, hand off to WP's own pagination link. Disabling there
		// would kill the feature on the exact view that exists because there are
		// too many rows to hold. One page load per 25 candidates, not per step.
		var listPrevPageUrl = ( listIdx === 0 ) ? listPageBoundaryUrl( 'prev' ) : '';
		var listNextPageUrl = ( listIdx >= 0 && listIdx === listSeq.length - 1 ) ? listPageBoundaryUrl( 'next' ) : '';

		function listStep( row, pageUrl ) {
			if ( row ) {
				return function () { setOpenItem( { id: row.id, name: row.name || '' } ); };
			}
			if ( pageUrl ) {
				return function () { window.location.assign( pageUrl ); };
			}
			return null;
		}

		var moveFlow = useMoveFlow( stages, {
			onOptimistic: null,
			onApplied: function ( res, appId, stageId ) {
				// A teammate's newer move, already shown, stays.
				if ( res && res.application ) {
					listTakeStage( res.application, stages );
				} else {
					patchListStageBadge( appId, stageId, stages );
				}
				// A fresh confirmed move (e.g. a successful "Move anyway" retry)
				// supersedes any conflict banner still showing for this app.
				setDrawerConflict( function ( cur ) { return cur && cur.appId === appId ? null : cur; } );
			},
			onError: function ( err, appId, prevStageId, stageId, status ) {
				if ( err && err.conflict ) {
					handleMoveConflict( err, appId, stageId, {
						stages: stages,
						reconcile: function ( application ) {
							if ( application ) {
								listTakeStage( application, stages );
							}
						},
						isDrawerOpen: function ( id ) { return openIdRef.current === id; },
						setDrawerConflict: setDrawerConflict,
						requestMove: moveFlow.requestMove,
						// No client-side board to reload here — the List's rows are
						// server-rendered HTML, so "resync everything" means the page.
						refresh: function () { window.location.reload(); },
						isList: true,
					} );
					return;
				}

				// No optimistic row state to revert — the badge simply stays as
				// it was, same as any other failed background save — but the
				// failure itself must not be silent: surface it the same way
				// the Board does.
				if ( err && err.sessionExpired ) {
					sessionExpiredToast();
					return;
				}

				shared.ui.toast( {
					id: 'vakanssi-move-error-' + appId,
					tone: 'error',
					message: __( 'Could not move that candidate.', 'vakanssi' ),
					// The freshest status this host knows (listStatusRef, fed by
					// the drawer), else the one the failed move was decided on.
					actions: [ { label: __( 'Try again', 'vakanssi' ), onClick: function () { moveFlow.requestMove( appId, stageId, prevStageId, listNameRef.current[ appId ], undefined, listStatusOf( appId, status ) ); } } ],
				} );
			},
		} );

		// Delegated click interception + the ?open= deep link. Both only ever
		// run when this component is mounted, i.e. only on the List view (see
		// the root guard below), so they can't collide with the Board's own
		// deep-link consumption on the same page load.
		useEffect( function () {
			var deepLink = window.location.search.match( /[?&]open=(\d+)/ );
			// Arriving from a page-boundary step: open whichever end of this page
			// continues the sequence the operator was walking.
			var edge = window.location.search.match( /[?&]vakanssi_open=(first|last)/ );
			if ( ! deepLink && edge ) {
				var seq = listSequence();
				var pick = 'first' === edge[ 1 ] ? seq[ 0 ] : seq[ seq.length - 1 ];
				if ( pick ) {
					setOpenItem( { id: pick.id, name: pick.name || '' } );
				}
				stripOpenParam();
			}
			if ( deepLink ) {
				// Named from the row, so the stage-move prompt and its "Try
				// again" name the candidate as a click-opened drawer's do.
				var linkedId = parseInt( deepLink[ 1 ], 10 );
				setOpenItem( { id: linkedId, name: listRowName( linkedId ) } );
				// D3: the row's "new" mark clears from the drawer's onViewed
				// callback (fired only after its GET confirms the server marked
				// it viewed) — not optimistically here at open-time.
				// The URL brought us here; once consumed it must not linger,
				// or every sortable column-header link (which WP bakes the
				// full current query string into) would re-trigger it.
				stripOpenParam();
			}

			function onClick( e ) {
				// Modified/non-primary clicks (open in new tab/window, etc.)
				// must pass through untouched — they land on the href's own
				// board deep-link, which is the correct fallback.
				if ( e.defaultPrevented || 0 !== e.button || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey ) {
					return;
				}
				var link = e.target.closest ? e.target.closest( '.wp-list-table a[href*="open="]' ) : null;
				if ( ! link ) {
					return;
				}
				// Only intercept links inside a data row. When the current
				// URL already carries `open=`, WP core's sortable
				// column-header links (rendered in <th>, not <td>/<tbody>)
				// inherit that whole query string too — those must be left
				// alone so sort clicks aren't hijacked into the drawer.
				if ( ! link.closest( 'td' ) && ! link.closest( 'tbody' ) ) {
					return;
				}
				var idMatch = link.getAttribute( 'href' ).match( /[?&]open=(\d+)/ );
				if ( ! idMatch ) {
					return;
				}
				e.preventDefault();
				// The rendered link text already carries PHP's own
				// "(no name)" placeholder for an unnamed candidate; treat
				// that the same as "no name" so the drawer falls back to the
				// same generic title Board/Profile use elsewhere, instead of
				// literally showing "(no name)".
				var linkText = listLinkName( link );
				var name = linkText && linkText !== __( '(no name)', 'vakanssi' ) ? linkText : '';
				setOpenItem( { id: parseInt( idMatch[ 1 ], 10 ), name: name } );
				// D3: see the deep-link branch above — cleared from onViewed, not here.
			}

			document.addEventListener( 'click', onClick );
			return function () {
				document.removeEventListener( 'click', onClick );
			};
		}, [] );

		return el(
			Fragment,
			null,
			// Move failures/conflicts now surface as a toast or drawer banner
			// (useMoveFlow's onError → handleMoveConflict, wired above) instead
			// of an inline notice here.
			openItem
				? el( Profile, {
					id: openItem.id,
					title: openItem.name,
					stages: stages,
					onPrev: listStep( listPrevRow, listPrevPageUrl ),
					onNext: listStep( listNextRow, listNextPageUrl ),
					navPrevName: listPrevRow ? listPrevRow.name : '',
					navNextName: listNextRow ? listNextRow.name : '',
					// No stage: a list page is one flat run of rows, so the label
					// says "listed on this page" rather than naming a column.
					navPosition: ( listIdx >= 0 && listSeq.length > 1 )
						? { index: listIdx + 1, total: listSeq.length, stage: '' }
						: null,
					// Tells the drawer a move here also closes it, so a stage click
					// asks before discarding unsaved work, as closing does.
					closesOnMove: true,
					onMove: function ( appId, stageId, prevStageId, status ) {
						rememberListStatus( appId, status );
						rememberListName( appId, openItem.name );
						moveFlow.requestMove( appId, stageId, prevStageId, openItem.name, undefined, status );
						// The List drawer keeps its close-on-move behavior — the shared
						// stage button no longer closes, so close it here. (The board
						// deliberately stays open with inline feedback instead.)
						setOpenItem( null );
						setDrawerConflict( null );
					},
					onClose: function () { setOpenItem( null ); setDrawerConflict( null ); },
					// Remove the deleted row from the list DOM and close the drawer
					// (this host has no client-side row array — it patches the table).
					// The row always goes; the drawer closes only when the id being
					// reported is still the open one, read from openIdRef rather
					// than this render's `openItem` because a DELETE can resolve
					// well after the operator stepped on. Same rule as the Board's
					// onDeleted.
					onDeleted: function ( id ) {
						markDirty();
						var row = findListRow( id );
						if ( row ) { row.remove(); }
						if ( openIdRef.current !== id ) { return; }
						setOpenItem( null );
						setDrawerConflict( null );
					},
					// D3: clear the row's "new" mark only once the drawer's own
					// GET confirms the server marked it viewed (ViewTracker) —
					// mirrors the Board's markViewed, patching the row DOM since
					// this host has no client-side row state to update instead.
					onViewed: function ( id, payload ) {
						patchListRowViewed( id );
						// The drawer's GET is a server read of this row too.
						if ( payload && payload.application && payload.application.id === id ) {
							listTakeStage( payload.application, stages );
							listTakeDetails( payload.application );
						}
						// A drawer opened with no name (a deep link to a row not
						// on this page) takes the one its own GET loaded, so the
						// stage-move prompt and "Try again" name the candidate.
						var fetched = payload && payload.application ? payload.application.candidate_name || '' : '';
						if ( fetched && openIdRef.current === id && ! openNameRef.current ) {
							setOpenItem( { id: id, name: fetched } );
						}
					},
						onOpenRelated: function ( id ) {
							// Same person's other application, opened in place over
							// the list; keep the person's name as the drawer title.
							setOpenItem( { id: id, name: openItem && openItem.name ? openItem.name : '' } );
						},
					onStatusChanged: rememberListStatus,
					// Same as the Board's: every rating the drawer learns reaches
					// the row's Rating cell through takeRating() with this host.
					ratingHost: listRatingHostRef.current,
					onEdited: function ( payload ) {
						if ( ! payload || ! payload.application ) {
							return;
						}
						// A newer stage or name already on the row (a
						// teammate's) stays; see the Board's onEdited.
						listTakeStage( payload.application, stages );
						listTakeDetails( payload.application );
						// The open drawer's name feeds the stage-move prompt and
						// its "Try again"; after a rename they must use the new
						// one. Only for the application still open (the save can
						// land after a step to another).
						if ( openIdRef.current && Number( payload.application.id ) === openIdRef.current ) {
							setOpenItem( { id: openIdRef.current, name: payload.application.candidate_name || '' } );
						}
					},
					// A stale-move conflict banner, but only if it's for THIS open
					// app (belt-and-suspenders: handleMoveConflict already gates on
					// isDrawerOpen before setting it, so this should always agree).
					drawerConflict: ( drawerConflict && drawerConflict.appId === openItem.id ) ? drawerConflict : null,
				} )
				: null,
			moveFlow.confirmModal
		);
	}

	var root = document.getElementById( 'vakanssi-pipeline-root' );
	if ( root ) {
		if ( wp.element.createRoot ) {
			wp.element.createRoot( root ).render( el( Board ) );
		} else {
			wp.element.render( el( Board ), root );
		}
	}

	// The List view's drawer host is a separate, independent mount: it only
	// exists when InboxPage renders the list branch, so a given page load only
	// ever has one of these two roots in the DOM — they can't double-bind.
	var listRoot = document.getElementById( 'vakanssi-list-drawer-root' );
	if ( listRoot ) {
		// D6: reload once if this List page is restored from bfcache after a
		// move/edit happened elsewhere in the tab (e.g. Board) since it was
		// frozen. Never fires on a plain load/reload (only when persisted),
		// and the flag is cleared before reloading so it can't loop.
		window.addEventListener( 'pageshow', function ( e ) {
			if ( ! e.persisted ) {
				return;
			}
			var dirty = false;
			try {
				dirty = '1' === window.sessionStorage.getItem( DIRTY_FLAG );
			} catch ( err ) {
				dirty = false;
			}
			if ( ! dirty ) {
				return;
			}
			try {
				window.sessionStorage.removeItem( DIRTY_FLAG );
			} catch ( err ) {
				// Ignore: best-effort cleanup before the reload below.
			}
			window.location.reload();
		} );

		if ( wp.element.createRoot ) {
			wp.element.createRoot( listRoot ).render( el( ListDrawerHost ) );
		} else {
			wp.element.render( el( ListDrawerHost ), listRoot );
		}
	}
} )( window.wp, window.vakanssiPipeline );
