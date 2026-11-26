/**
 * Careers listing — progressive-enhancement filters (search / team / remote / sort).
 *
 * The listing is fully server-rendered and works with no JS at all: every role
 * is in the DOM. This script does not reveal the command bar — the bar renders
 * visible unconditionally (see Shortcodes::render_jobs) and is simply inert
 * when scripting is off. Revealing it from here used to shift the page
 * a second in. All this does is wire the controls up and filter/sort the
 * rows in place — no query changes. Active filters surface as removable chips
 * in the meta line. `.vakanssi-enhanced` is still set, purely as the per-board
 * "already initialised" guard, so multiple `[vakanssi_jobs]` on one page each
 * work independently.
 *
 * The one network path: on a paginated listing (the board carries
 * data-hp-page-urls, see Shortcodes::render_jobs), the rows on the OTHER pages
 * are not in the DOM, so a search or filter would silently cover this page
 * only. The first time a filter is used, the other pages are fetched (the same
 * URLs the nav links to), their server-rendered rows are adopted into the list
 * and the filters run across every role; the nav hides while a filter is
 * active and comes back once it clears. No endpoint, no client-side markup.
 */
( function () {
	'use strict';

	// Ids given to count lines that have none, so a results line can name
	// itself by its count (one page can hold several boards).
	var countIds = 0;

	function ready( fn ) {
		if ( 'loading' !== document.readyState ) {
			fn();
		} else {
			document.addEventListener( 'DOMContentLoaded', fn );
		}
	}

	function escHtml( value ) {
		return String( value ).replace( /[&<>"']/g, function ( ch ) {
			switch ( ch ) {
				case '&': return '&amp;';
				case '<': return '&lt;';
				case '>': return '&gt;';
				case '"': return '&quot;';
				default: return '&#39;';
			}
		} );
	}

	/**
	 * Put a value into a "%s"-style template literally.
	 *
	 * String#replace() reads `$&`, `$1` and friends in a replacement STRING as
	 * patterns, so a team named "R$&D" came out of the chip label as "R%sD".
	 * A replacement function's return value is used as it is.
	 *
	 * @param {string} tpl   Template.
	 * @param {string} token Placeholder, e.g. '%s'.
	 * @param {*}      value Value to put in.
	 * @return {string} The filled template.
	 */
	function fill( tpl, token, value ) {
		return String( tpl ).replace( token, function () {
			return String( value );
		} );
	}

	function textOf( row, selector ) {
		var el = row.querySelector( selector );
		return el ? el.textContent.trim().toLowerCase() : '';
	}

	function initBoard( board ) {
		if ( board.classList.contains( 'vakanssi-enhanced' ) ) {
			return;
		}
		var rows = [].slice.call( board.querySelectorAll( '.vakanssi-job' ) );
		if ( ! rows.length ) {
			return;
		}

		var list = board.querySelector( '.vakanssi-jobs' );
		var searchInput = board.querySelector( '[data-hp-search-input]' );
		var deptSelect = board.querySelector( '[data-hp-dept-select]' );
		var sortSelect = board.querySelector( '[data-hp-sort-select]' );
		var remoteToggle = board.querySelector( '[data-hp-remote-toggle]' );
		var remoteLabel = board.querySelector( '.vakanssi-jobs-remote-label' );
		var countEl = board.querySelector( '[data-hp-count]' );
		var noResults = board.querySelector( '[data-hp-noresults]' );
		var activeFilters = board.querySelector( '[data-hp-activefilters]' );

		var state = { q: '', dept: '', remote: false, sort: 'newest' };
		board.classList.add( 'vakanssi-enhanced' );

		// The server-rendered count spans EVERY page of a paginated listing
		// ("25 open roles" above 20 rows); the filters below only see this
		// page's rows. Recounting from the rows once a filter clears would
		// silently rewrite the total to the page size, so keep the server's
		// wording and put it back whenever no filter is active.
		var serverCount = countEl ? countEl.textContent : '';

		// Cross-page filtering (paginated boards only). `pageUrls` lists every
		// page in order with null in this page's own slot; `boardIndex` finds
		// this board's twin in a fetched page when a Page carries more than one
		// listing; `nav` is the page links printed right after the board.
		var pageUrls = [];
		try {
			pageUrls = JSON.parse( board.getAttribute( 'data-hp-page-urls' ) || '[]' );
		} catch ( e ) {
			pageUrls = [];
		}
		if ( ! Array.isArray( pageUrls ) || pageUrls.indexOf( null ) < 0 ) {
			pageUrls = [];
		}
		var boardIndex = [].indexOf.call( document.querySelectorAll( '[data-hp-jobs-board]' ), board );
		var nav = board.nextElementSibling && board.nextElementSibling.classList.contains( 'vakanssi-jobs-pagination' )
			? board.nextElementSibling
			: null;
		var extraState = 'idle'; // idle → loading → done
		var extraComplete = false; // every other page arrived (nav can stay hidden while filtering)
		var slots = []; // rows per page, in page order; this page's slot holds the server-rendered rows

		// Every team a row is listed under: its own teams and their parent
		// teams, as the server's `department` attribute matches them. A row
		// rebuilt by a listing_row filter may carry only the older single
		// data-hp-dept; match that alone then.
		function rowTeams( row ) {
			var teams = row.getAttribute( 'data-hp-depts' );
			if ( null === teams ) {
				teams = row.getAttribute( 'data-hp-dept' ) || '';
			}
			return teams.split( /\s+/ );
		}

		function filtering() {
			return !! ( state.q || state.dept || state.remote );
		}

		function fetchPage( url ) {
			var request;
			try {
				request = window.fetch( url, { credentials: 'same-origin' } );
			} catch ( e ) {
				// A fetch that throws (blocked, broken polyfill) must never take
				// this page's own filtering down with it.
				request = Promise.reject( e );
			}
			return request
				.then( function ( response ) {
					if ( ! response.ok ) {
						throw new Error( 'fetch failed' );
					}
					return response.text();
				} )
				.then( function ( html ) {
					var doc = new window.DOMParser().parseFromString( html, 'text/html' );
					var twin = doc.querySelectorAll( '[data-hp-jobs-board]' )[ boardIndex ];
					if ( ! twin ) {
						throw new Error( 'no board' );
					}
					return [].map.call( twin.querySelectorAll( '.vakanssi-job' ), function ( row ) {
						var adopted = document.importNode( row, true );
						adopted.setAttribute( 'data-hp-extra', '1' );
						adopted.hidden = true;
						return adopted;
					} );
				} );
		}

		function loadOtherPages() {
			if ( 'idle' !== extraState || ! pageUrls.length || ! list || 'function' !== typeof window.fetch || 'undefined' === typeof window.DOMParser ) {
				return;
			}
			extraState = 'loading';
			extraComplete = true;
			slots = pageUrls.map( function ( url ) {
				return null === url ? rows.slice() : [];
			} );
			// One page at a time, in page order (the first request starts right
			// away): gentle on the server, and the list is rebuilt in page order
			// once everything is in.
			var chain = null;
			pageUrls.forEach( function ( url, index ) {
				if ( null === url ) {
					return;
				}
				var step = function () {
					return fetchPage( url ).then(
						function ( adopted ) {
							slots[ index ] = adopted;
							adopted.forEach( function ( row ) {
								list.appendChild( row );
							} );
						},
						function () {
							extraComplete = false; // keep the nav usable: some roles never arrived.
						}
					);
				};
				chain = chain ? chain.then( step ) : step();
			} );
			( chain || Promise.resolve() ).then( function () {
				// Newest first across every page = page order, this page in its slot.
				rows = [].concat.apply( [], slots );
				extraState = 'done';
				sortRows();
				apply();
			} );
		}

		// `closed` is how many of the `n` visible rows are closed roles, which
		// only happens on a listing that opted into expired jobs. Calling those
		// survivors "open roles" after a filter would put back the untruth the
		// server-rendered count avoids, so the closed wording follows filtering.
		function countText( n, closed ) {
			if ( ! countEl ) {
				return '';
			}
			if ( closed > 0 ) {
				var closedTpl = 1 === n
					? countEl.getAttribute( 'data-hp-count-closed-one' )
					: countEl.getAttribute( 'data-hp-count-closed-many' );
				if ( closedTpl ) {
					return fill( fill( closedTpl, '%1$s', n ), '%2$s', closed );
				}
			}
			var tpl = 1 === n
				? countEl.getAttribute( 'data-hp-count-one' )
				: countEl.getAttribute( 'data-hp-count-many' );
			return tpl ? fill( tpl, '%s', n ) : String( n );
		}

		function chipHtml( kind, label ) {
			var tpl = activeFilters ? activeFilters.getAttribute( 'data-hp-remove-label' ) : '';
			var aria = tpl ? fill( tpl, '%s', label ) : label;
			// dir="auto": a chip reads in the direction of its own words, so an
			// English team name on a right-to-left page keeps its start and is
			// cut at its end.
			return '<span class="vakanssi-jobs-activefilter">' +
				'<span class="vakanssi-jobs-activefilter-text" dir="auto">' + escHtml( label ) + '</span>' +
				// has-background / has-text-color opt the control out of Twenty
				// Twenty-One's (0,3,1) button paint; see ApplicationForm::render().
				'<button type="button" class="vakanssi-jobs-activefilter-x has-background has-text-color" data-hp-clear="' + kind + '" aria-label="' + escHtml( aria ) + '">' +
				'<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true" focusable="false"><path d="M18 6 6 18M6 6l12 12"></path></svg>' +
				'</button></span>';
		}

		// The results line (the count and the chips) as a focus target for
		// script: tabindex -1 (never a tab stop), a group named by the count
		// it holds, so a screen reader says where focus is ("3 open roles").
		function resultsLine() {
			var line = board.querySelector( '.vakanssi-jobs-summary' ) || ( activeFilters && activeFilters.parentNode );
			if ( ! line || 'function' !== typeof line.focus ) {
				return null;
			}
			if ( ! line.hasAttribute( 'tabindex' ) ) {
				line.setAttribute( 'tabindex', '-1' );
			}
			if ( countEl && line.contains( countEl ) && ! line.hasAttribute( 'aria-labelledby' ) ) {
				if ( ! countEl.id ) {
					countEl.id = 'vakanssi-jobs-count-' + ( ++countIds );
				}
				line.setAttribute( 'role', 'group' );
				line.setAttribute( 'aria-labelledby', countEl.id );
			}
			return line;
		}

		// The chips as last written, and whether the chip click handler below
		// places focus itself after this rebuild.
		var chipsHtml = null;
		var clearing = false;

		function chipControl( kind ) {
			if ( 'dept' === kind ) {
				return deptSelect;
			}
			return 'remote' === kind ? remoteToggle : null;
		}

		function renderActiveFilters() {
			if ( ! activeFilters ) {
				return;
			}
			var html = '';
			if ( deptSelect && state.dept ) {
				var opt = deptSelect.options[ deptSelect.selectedIndex ];
				html += chipHtml( 'dept', opt ? opt.text : state.dept );
			}
			if ( remoteToggle && state.remote ) {
				html += chipHtml( 'remote', remoteLabel ? remoteLabel.textContent.trim() : 'Remote' );
			}
			// apply() runs again when the other pages land, with the same
			// filters: the same chips stay, and so does focus on one of them.
			if ( html === chipsHtml ) {
				return;
			}
			// Rewriting the chips removes the button that has focus, and focus
			// would fall to the page itself. Put it back on the same chip, else
			// the chip now in its place (or the last one), else the control that
			// chip came from.
			var focused = activeFilters.ownerDocument.activeElement;
			var kind = ! clearing && focused && focused !== activeFilters && activeFilters.contains( focused )
				? focused.getAttribute( 'data-hp-clear' )
				: null;
			var index = kind ? [].indexOf.call( activeFilters.querySelectorAll( '[data-hp-clear]' ), focused ) : -1;
			activeFilters.innerHTML = html;
			chipsHtml = html;
			if ( ! kind ) {
				return;
			}
			var chips = activeFilters.querySelectorAll( '[data-hp-clear]' );
			var target = activeFilters.querySelector( '[data-hp-clear="' + kind + '"]' ) ||
				chips[ Math.min( index, chips.length - 1 ) ] ||
				chipControl( kind ) ||
				resultsLine();
			if ( target && 'function' === typeof target.focus ) {
				target.focus();
			}
		}

		function apply() {
			var active = filtering();
			if ( active ) {
				loadOtherPages();
			}
			var shown = 0;
			var shownClosed = 0;
			rows.forEach( function ( row ) {
				var ok = true;
				// Rows fetched from other pages exist only for filtering; with no
				// filter active this is page N again, and the nav is the way on.
				if ( ! active && row.hasAttribute( 'data-hp-extra' ) ) {
					ok = false;
				}
				if ( ok && state.dept && rowTeams( row ).indexOf( state.dept ) < 0 ) {
					ok = false;
				}
				if ( ok && state.remote && '1' !== row.getAttribute( 'data-hp-remote' ) ) {
					ok = false;
				}
				if ( ok && state.q && ( row.getAttribute( 'data-hp-search' ) || '' ).indexOf( state.q ) < 0 ) {
					ok = false;
				}
				row.hidden = ! ok;
				if ( ok ) {
					shown++;
					if ( '1' === row.getAttribute( 'data-hp-closed' ) ) {
						shownClosed++;
					}
				}
			} );
			if ( noResults ) {
				// Not while other pages are still arriving: a match on page 2
				// would flash "no roles" first.
				noResults.hidden = 0 !== shown || 'loading' === extraState;
				// A board whose filters cover this page only (past the fetch
				// cap) must not claim no role matches anywhere.
				if ( ! noResults.hidden && board.hasAttribute( 'data-hp-page-only' ) && noResults.getAttribute( 'data-hp-noresults-page' ) ) {
					noResults.textContent = noResults.getAttribute( 'data-hp-noresults-page' );
				}
			}
			if ( countEl ) {
				// While other pages are still arriving neither the partial tally
				// nor the server total is true; say nothing until it is.
				var next = serverCount;
				if ( 'loading' === extraState ) {
					next = '';
				} else if ( active ) {
					next = countText( shown, shownClosed );
				}
				// The count is a live region (role="status"): rewriting it with
				// the same words would have a screen reader say them again on
				// every keystroke, so only a change is written.
				if ( countEl.textContent !== next ) {
					countEl.textContent = next;
				}
			}
			if ( nav ) {
				// While a filter runs across every page the page links would
				// only re-page an unfiltered list; they come back when it clears
				// (or stay if some page never arrived, so nothing is unreachable).
				nav.hidden = active && ( 'loading' === extraState || extraComplete );
			}
			renderActiveFilters();
		}

		// Reorder the rendered rows in place. 'newest' restores the original
		// server order (date, then a stable ID tiebreak); the others sort by the
		// visible title / team text so they match what the reader sees.
		function sortRows() {
			if ( ! list ) {
				return;
			}
			var ordered;
			if ( 'az' === state.sort ) {
				ordered = rows.slice().sort( function ( a, b ) {
					return textOf( a, '.vakanssi-job-title' ).localeCompare( textOf( b, '.vakanssi-job-title' ) );
				} );
			} else if ( 'team' === state.sort ) {
				ordered = rows.slice().sort( function ( a, b ) {
					var ta = textOf( a, '.vakanssi-job-dept' );
					var tb = textOf( b, '.vakanssi-job-dept' );
					if ( ta === tb ) {
						return textOf( a, '.vakanssi-job-title' ).localeCompare( textOf( b, '.vakanssi-job-title' ) );
					}
					if ( ! ta ) {
						return 1; // Roles with no team sink to the bottom.
					}
					if ( ! tb ) {
						return -1;
					}
					return ta.localeCompare( tb );
				} );
			} else {
				ordered = rows; // Original DOM order.
			}
			ordered.forEach( function ( row ) {
				list.appendChild( row );
			} );
		}

		if ( searchInput ) {
			searchInput.addEventListener( 'input', function () {
				state.q = searchInput.value.trim().toLowerCase();
				apply();
			} );
		}

		if ( deptSelect ) {
			deptSelect.addEventListener( 'change', function () {
				state.dept = deptSelect.value || '';
				apply();
			} );
		}

		if ( remoteToggle ) {
			remoteToggle.addEventListener( 'change', function () {
				state.remote = remoteToggle.checked;
				apply();
			} );
		}

		if ( sortSelect ) {
			sortSelect.addEventListener( 'change', function () {
				state.sort = sortSelect.value || 'newest';
				sortRows();
			} );
		}

		if ( activeFilters ) {
			activeFilters.addEventListener( 'click', function ( event ) {
				var btn = event.target.closest ? event.target.closest( '[data-hp-clear]' ) : null;
				if ( ! btn ) {
					return;
				}
				var kind = btn.getAttribute( 'data-hp-clear' );
				var control = null;
				if ( 'dept' === kind && deptSelect ) {
					deptSelect.value = '';
					state.dept = '';
					control = deptSelect;
				} else if ( 'remote' === kind && remoteToggle ) {
					remoteToggle.checked = false;
					state.remote = false;
					control = remoteToggle;
				}
				clearing = true;
				try {
					apply();
				} finally {
					clearing = false;
				}
				// The chips are rebuilt above, so the button that had focus is
				// gone and focus would fall to the page itself. It always moves
				// somewhere on purpose. A click that Enter or Space fires has
				// detail 0: focus goes to the remaining chip's clear button, or
				// else to the control whose filter was just cleared, where the
				// next choice is made, and its ring shows. Every other click has
				// detail 1 or more: a mouse, a touch, and also a screen reader's
				// or switch/voice control's activation (Chromium's and WebKit's
				// simulated clicks for assistive tech carry detail 1). Focus goes
				// to the results line instead (resultsLine()), which is not a
				// control, so it draws no ring, and a screen reader announces it
				// by the count it holds. A script-focused select would match
				// :focus-visible in Chrome and ring after a mouse click. The
				// Team and Remote chips follow the same rule.
				if ( event.detail > 0 ) {
					var line = resultsLine();
					if ( line ) {
						line.focus();
					}
					return;
				}
				var remaining = activeFilters.querySelector( '[data-hp-clear]' );
				var target = remaining || control || resultsLine();
				if ( target && 'function' === typeof target.focus ) {
					target.focus();
				}
			} );
		}
	}

	/**
	 * Double-submit guard for the native apply form (progressive enhancement —
	 * the form fully works server-side with no JS at all; this only prevents an
	 * impatient double-click/double-Enter from posting the application twice).
	 * On submit, disables the submit button (which also blocks a second
	 * implicit-submission Enter press — a form with only a disabled submit
	 * button has no default button to trigger) and swaps in the localized busy
	 * label carried on the button's data-hp-busy-text attribute (see
	 * ApplicationForm::render()). It is not re-enabled on the same page: the
	 * browser is navigating away on submit, and a validation-blocked submit
	 * (e.g. a missing required field) never fires the 'submit' event in the
	 * first place. Going Back is the exception, see restoreApplyButtons().
	 *
	 * @param {HTMLFormElement} form The apply form.
	 * @return void
	 */
	function initApplyForm( form ) {
		if ( form.hasAttribute( 'data-hp-guarded' ) ) {
			return;
		}
		form.setAttribute( 'data-hp-guarded', '1' );

		// The address this page was opened at, so the server can read the
		// utm_* tags of the link the applicant followed. The page's own
		// markup cannot carry it: a page cache may have rendered that for
		// someone who arrived through another link.
		var landing = form.querySelector( '[data-hp-landing]' );
		function setLanding() {
			if ( landing ) {
				landing.value = String( window.location.href );
			}
		}
		setLanding();

		form.addEventListener( 'submit', function () {
			setLanding();
			var btn = form.querySelector( '.vakanssi-apply-button' );
			if ( ! btn || btn.disabled ) {
				return;
			}
			var busyText = btn.getAttribute( 'data-hp-busy-text' );
			// The width the idle label gave it, held while the shorter or
			// longer busy label shows, so the button does not jump.
			var width = btn.getBoundingClientRect ? btn.getBoundingClientRect().width : 0;
			btn.setAttribute( 'data-hp-idle-text', btn.textContent );
			btn.disabled = true;
			if ( width > 0 ) {
				btn.style.minWidth = width + 'px';
			}
			if ( busyText ) {
				btn.textContent = busyText;
			}
			var spinner = document.createElement( 'span' );
			spinner.className = 'vakanssi-busy-spinner';
			spinner.setAttribute( 'aria-hidden', 'true' );
			btn.insertBefore( spinner, btn.firstChild );
			// The busy state, said three ways: aria-busy on the form, a
			// spinner and an is-busy class on the button, and a polite status
			// line that a screen reader announces (the button's own label
			// change is not).
			btn.classList.add( 'is-busy' );
			form.setAttribute( 'aria-busy', 'true' );
			var status = form.querySelector( '.vakanssi-form-status' );
			if ( status ) {
				status.textContent = btn.getAttribute( 'data-hp-busy-status' ) || busyText || '';
			}
		} );

		initCvControl( form );
		initPhoneControl( form );
		initErrorMarks( form );
	}

	/**
	 * The CV control's two additions, both progressive: without script the
	 * native control and the server's checks still work.
	 *
	 * A size check the moment a file is chosen. A 6 MB file used to upload in
	 * full before the server refused it, with one message for an empty file
	 * and an oversized one and no limit stated. The limit and both messages
	 * come from the server (data-hp-max-bytes, -too-big, -empty), which stays
	 * the gate; the browser blocks the submit through setCustomValidity().
	 *
	 * The chosen file's full name on its own line, under the control, with a
	 * Remove button: the native control cut a long name off at small widths
	 * and had no way to clear a choice.
	 *
	 * @param {HTMLFormElement} form The apply form.
	 */
	function initCvControl( form ) {
		var input = form.querySelector( 'input[type="file"][data-hp-max-bytes]' );
		if ( ! input || input.hasAttribute( 'data-hp-cv-ready' ) ) {
			return;
		}
		input.setAttribute( 'data-hp-cv-ready', '1' );
		var base = input.id || 'vakanssi_cv';

		var line = document.createElement( 'span' );
		line.className = 'vakanssi-file-chosen';
		line.id = base + '_chosen';
		input.parentNode.insertBefore( line, input.nextSibling );

		// What is said about the file goes to its own hidden live region, so
		// the visible line shows only the current state ("File removed." is
		// heard, not left on screen).
		var said = document.createElement( 'span' );
		said.className = 'screen-reader-text vakanssi-file-said';
		said.setAttribute( 'aria-live', 'polite' );
		input.parentNode.insertBefore( said, line.nextSibling );

		// The control is described by the chosen name and any problem, never
		// by the Remove button's label.
		var own = [ base + '_chosen_name', base + '_chosen_problem', base + '_note' ];

		// After a failed submission the server prints "Please attach your CV
		// again." under the control (ApplicationForm, id <base>_note). It is
		// true only while no file is chosen: it stayed on screen under
		// "Chosen file: cv.pdf" (2026-11-21). It hides with a file and comes
		// back when the file is removed, and describes the control only while
		// it shows.
		// Looked up inside this form: a second apply form on the page has its
		// own note.
		var note = form.querySelector( '[id="' + base + '_note"]' );
		var noteIds = note ? [ note.id ] : [];
		function describe( ids ) {
			var keep = ( input.getAttribute( 'aria-describedby' ) || '' ).split( ' ' ).filter( function ( id ) {
				return id && -1 === own.indexOf( id );
			} );
			keep = keep.concat( ids );
			if ( keep.length ) {
				input.setAttribute( 'aria-describedby', keep.join( ' ' ) );
			} else {
				input.removeAttribute( 'aria-describedby' );
			}
		}

		function render() {
			var file = input.files && input.files[ 0 ] ? input.files[ 0 ] : null;
			var max = parseInt( input.getAttribute( 'data-hp-max-bytes' ), 10 ) || 0;
			var problem = '';
			if ( file && 0 === file.size ) {
				problem = input.getAttribute( 'data-hp-empty' ) || '';
			} else if ( file && max > 0 && file.size > max ) {
				problem = input.getAttribute( 'data-hp-too-big' ) || '';
			}
			if ( input.setCustomValidity ) {
				input.setCustomValidity( problem );
			}

			while ( line.firstChild ) {
				line.removeChild( line.firstChild );
			}
			if ( note ) {
				note.hidden = !! file;
			}
			if ( ! file ) {
				line.classList.remove( 'has-file', 'has-problem' );
				describe( noteIds );
				return;
			}

			// The file name is its own direction-isolated run (dir="auto"),
			// so a Hebrew name inside an English sentence, or the reverse,
			// keeps its own order.
			var name = document.createElement( 'span' );
			name.className = 'vakanssi-file-chosen__name';
			name.id = own[ 0 ];
			var parts = ( input.getAttribute( 'data-hp-chosen' ) || '%s' ).split( '%s' );
			var fileName = document.createElement( 'span' );
			fileName.className = 'vakanssi-file-chosen__file';
			fileName.setAttribute( 'dir', 'auto' );
			fileName.textContent = file.name;
			name.appendChild( document.createTextNode( parts[ 0 ] ) );
			name.appendChild( fileName );
			name.appendChild( document.createTextNode( parts.slice( 1 ).join( '%s' ) ) );
			line.appendChild( name );

			var remove = document.createElement( 'button' );
			remove.type = 'button';
			// has-background / has-text-color: Twenty Twenty-One paints every
			// button without them in its own charcoal (see the submit button
			// in ApplicationForm::render()).
			remove.className = 'vakanssi-file-chosen__remove has-background has-text-color';
			remove.textContent = input.getAttribute( 'data-hp-remove' ) || 'Remove';
			remove.setAttribute( 'aria-label', input.getAttribute( 'data-hp-remove-label' ) || remove.textContent );
			remove.addEventListener( 'click', function () {
				input.value = '';
				render();
				said.textContent = input.getAttribute( 'data-hp-removed' ) || '';
				input.focus();
			} );
			line.appendChild( remove );

			var ids = [ own[ 0 ] ];
			if ( problem ) {
				var msg = document.createElement( 'span' );
				msg.className = 'vakanssi-file-chosen__problem';
				msg.id = own[ 1 ];
				msg.textContent = problem;
				line.appendChild( msg );
				ids.push( own[ 1 ] );
			}
			said.textContent = problem || name.textContent;
			line.classList.add( 'has-file' );
			line.classList.toggle( 'has-problem', !! problem );
			describe( ids );
		}

		input.addEventListener( 'change', render );
		// A browser that restores the chosen file (Back, or a reload that
		// keeps form state) fires no change event.
		render();
	}

	/**
	 * The phone number checked as it is typed, by the server's own rule.
	 *
	 * A phone the server refuses ("ext 12") used to come back after the round
	 * trip with the CV to attach again. The tel input carries the rule's four
	 * regular expressions (CaptureService::PHONE_FORMAT, PHONE_DASHES,
	 * PHONE_SPACES and PHONE_PATTERN) and the server's message, and this runs
	 * the same steps: format characters removed, dashes and the slash made
	 * "-", spaces collapsed and the ends trimmed of spaces, then the pattern.
	 * A blank number is fine. The browser then blocks the submit with that
	 * message. tests/fixtures/phone-rule.json holds both sides to the same
	 * answers. The server stays the gate.
	 *
	 * @param {HTMLFormElement} form The apply form.
	 */
	function initPhoneControl( form ) {
		var input = form.querySelector( 'input[type="tel"][data-hp-phone-pattern]' );
		if ( ! input || input.hasAttribute( 'data-hp-phone-ready' ) || ! input.setCustomValidity ) {
			return;
		}
		input.setAttribute( 'data-hp-phone-ready', '1' );
		var steps;
		var rule;
		try {
			steps = [
				[ new RegExp( input.getAttribute( 'data-hp-phone-format' ), 'gu' ), '' ],
				[ new RegExp( input.getAttribute( 'data-hp-phone-dashes' ), 'gu' ), '-' ],
				[ new RegExp( input.getAttribute( 'data-hp-phone-spaces' ), 'gu' ), ' ' ],
			];
			rule = new RegExp( '^(?:' + input.getAttribute( 'data-hp-phone-pattern' ) + ')$', 'u' );
		} catch ( e ) {
			// A browser without the `u` flag leaves the check to the server.
			return;
		}

		function check() {
			var value = String( input.value || '' );
			// The server judges the number after WordPress's text sanitising,
			// which removes tags ("<b>123</b>") and %-octets ("%20") first, so it
			// accepts "050 <b>123</b> 4567". With a "<" or an octet in the
			// value the browser cannot tell what is left and leaves the answer
			// to the server rather than refusing a number the server takes.
			if ( /<|%[0-9a-f]{2}/i.test( value ) ) {
				input.setCustomValidity( '' );
				return;
			}
			for ( var i = 0; i < steps.length; i++ ) {
				value = value.replace( steps[ i ][ 0 ], steps[ i ][ 1 ] );
			}
			value = value.replace( /^ +| +$/g, '' );
			input.setCustomValidity( '' === value || rule.test( value ) ? '' : input.getAttribute( 'data-hp-phone-message' ) || '' );
		}

		input.addEventListener( 'input', check );
		input.addEventListener( 'change', check );
		check();
	}

	/**
	 * Clear a field's server-side error mark once it has been corrected.
	 *
	 * The server marks each field its error names with aria-invalid and points
	 * aria-describedby at that line of the notice. Once the field is valid
	 * again both go, so a screen reader does not keep calling a fixed field
	 * invalid. A checkbox group (a fieldset) counts as fixed when one of its
	 * boxes is ticked.
	 *
	 * @param {HTMLFormElement} form The apply form.
	 */
	function initErrorMarks( form ) {
		function clear( el ) {
			el.removeAttribute( 'aria-invalid' );
			var ids = ( el.getAttribute( 'aria-describedby' ) || '' ).split( ' ' ).filter( function ( id ) {
				return id && 0 !== id.indexOf( 'vakanssi-error-' );
			} );
			if ( ids.length ) {
				el.setAttribute( 'aria-describedby', ids.join( ' ' ) );
			} else {
				el.removeAttribute( 'aria-describedby' );
			}
		}

		function update( event ) {
			var el = event.target;
			if ( ! el || ! el.closest ) {
				return;
			}
			if ( 'true' === el.getAttribute( 'aria-invalid' ) && el.checkValidity && el.checkValidity() ) {
				if ( 'checkbox' !== el.type || el.checked || ! el.required ) {
					clear( el );
				}
			}
			var group = el.closest( 'fieldset[aria-invalid="true"]' );
			if ( group && group.querySelector( 'input:checked' ) ) {
				clear( group );
			}
		}

		form.addEventListener( 'input', update );
		form.addEventListener( 'change', update );
	}

	/**
	 * After a failed submission the server prints the error notice above the
	 * form, with each field it names marked aria-invalid and pointed at its
	 * message. Move focus to the notice so a keyboard or screen-reader user
	 * starts there: a role=alert that is already on the page when it loads is
	 * not reliably announced, and focus used to stay on the page body.
	 *
	 * @param {HTMLElement} notice The error notice.
	 */
	function initApplyError( notice ) {
		if ( notice.hasAttribute( 'data-hp-focused' ) ) {
			return;
		}
		notice.setAttribute( 'data-hp-focused', '1' );
		notice.setAttribute( 'tabindex', '-1' );
		notice.focus();

		// Each line links to its field (`#<control id>`). A bare fragment
		// jump scrolls the control itself to the top of the window, which
		// leaves the words that say what to fix above it, off-screen: a
		// checkbox group's question (its legend) or a field's label. So the
		// link scrolls the field's wrapper (the .vakanssi-field fieldset or
		// paragraph, whose top is that legend or label) to the top, then
		// focuses the control without scrolling again. With no script the
		// plain jump still focuses the control.
		notice.addEventListener( 'click', function ( event ) {
			var link = event.target && event.target.closest ? event.target.closest( 'a[href^="#"]' ) : null;
			if ( ! link || ! notice.contains( link ) || event.defaultPrevented || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey ) {
				return;
			}
			var id = ( link.getAttribute( 'href' ) || '' ).slice( 1 );
			var control = id ? notice.ownerDocument.getElementById( id ) : null;
			if ( ! control || 'function' !== typeof control.focus ) {
				return;
			}
			// A field folded inside a closed <details> is opened first, or
			// there would be nothing on screen to scroll to or focus.
			for ( var node = control.parentNode; node && node.tagName; node = node.parentNode ) {
				if ( 'DETAILS' === node.tagName && ! node.open ) {
					node.open = true;
				}
			}
			var wrapper = control.closest ? control.closest( '.vakanssi-field, fieldset' ) : null;
			var anchor = wrapper || control;
			// Still not rendered (hidden by a theme or another script): leave
			// the link to the browser's own jump.
			if ( anchor.getClientRects && 0 === anchor.getClientRects().length ) {
				return;
			}
			event.preventDefault();
			if ( anchor.scrollIntoView ) {
				try {
					anchor.scrollIntoView( { block: 'start', behavior: 'instant' } );
				} catch ( e ) {
					anchor.scrollIntoView( true );
				}
			}
			try {
				control.focus( { preventScroll: true } );
			} catch ( e ) {
				control.focus();
			}
		} );

		// The redirect lands on #vakanssi-apply, and the browser's own jump
		// to that fragment, which runs as the page finishes loading, moves
		// focus to the page itself (the form wrapper is not focusable). Focus
		// the notice again once that has happened, unless the visitor has
		// already moved on to a control.
		window.addEventListener( 'load', function () {
			window.setTimeout( function () {
				var doc = notice.ownerDocument;
				var active = doc.activeElement;
				if ( ! active || active === doc.body || active === doc.documentElement ) {
					notice.focus();
				}
			}, 0 );
		} );
	}

	/**
	 * Undo the submit guard when the browser restores the page from its
	 * back/forward cache.
	 *
	 * Going Back after submitting shows the page exactly as it was left, with
	 * the button disabled on its busy label, so the applicant had no way to
	 * submit again without reloading. Only buttons this guard disabled are
	 * touched (the data-hp-idle-text mark), and each gets its own label back.
	 *
	 * @param {PageTransitionEvent} event The pageshow event.
	 */
	function restoreApplyButtons( event ) {
		if ( ! event || ! event.persisted ) {
			return;
		}
		var buttons = document.querySelectorAll( '.vakanssi-form .vakanssi-apply-button[data-hp-idle-text]' );
		for ( var i = 0; i < buttons.length; i++ ) {
			buttons[ i ].disabled = false;
			buttons[ i ].textContent = buttons[ i ].getAttribute( 'data-hp-idle-text' );
			buttons[ i ].removeAttribute( 'data-hp-idle-text' );
			buttons[ i ].classList.remove( 'is-busy' );
			buttons[ i ].style.minWidth = '';
			var form = buttons[ i ].form;
			if ( form ) {
				form.removeAttribute( 'aria-busy' );
				var status = form.querySelector( '.vakanssi-form-status' );
				if ( status ) {
					status.textContent = '';
				}
			}
		}
	}

	window.addEventListener( 'pageshow', restoreApplyButtons );

	/**
	 * After a successful application the server renders a confirmation panel in
	 * place of the form (ApplicationForm::sent_panel()). Move focus there, so a
	 * screen reader announces the result rather than starting over at the top of
	 * the page, and drop the one-time `vakanssi_applied` / `vakanssi_emailed`
	 * flags from the address bar, so a copied or bookmarked link opens the job
	 * with its form instead of someone else's confirmation.
	 *
	 * @param {HTMLElement} panel The confirmation panel.
	 */
	function initApplySent( panel ) {
		if ( panel.hasAttribute( 'data-hp-focused' ) ) {
			return;
		}
		panel.setAttribute( 'data-hp-focused', '1' );
		panel.setAttribute( 'tabindex', '-1' );
		panel.focus();

		if ( window.history && window.history.replaceState && window.URL ) {
			try {
				var url = new window.URL( window.location.href );
				if ( url.searchParams.has( 'vakanssi_applied' ) ) {
					url.searchParams.delete( 'vakanssi_applied' );
					url.searchParams.delete( 'vakanssi_emailed' );
					url.hash = '';
					window.history.replaceState( window.history.state, '', url.toString() );
				}
			} catch ( e ) {
				// An unparseable URL leaves the address bar as it was.
			}
		}
	}

	/**
	 * The "Apply for this position" link under a job's title
	 * (JobDetails::apply_jump_html()) is a plain `#vakanssi-apply` link, so it
	 * works with no script. This adds what a bare fragment jump does not do:
	 * keyboard and screen-reader focus lands on the form's heading (a fragment
	 * jump only moves the sequential-navigation start point, and says nothing),
	 * and the scroll is smooth, except for a visitor who asked for reduced
	 * motion. A link whose target is missing (a theme or builder that left the
	 * form off the page) is left to the browser.
	 *
	 * @param {HTMLAnchorElement} link The jump link.
	 */
	function initApplyJump( link ) {
		if ( link.hasAttribute( 'data-hp-jump-ready' ) ) {
			return;
		}
		link.setAttribute( 'data-hp-jump-ready', '1' );

		link.addEventListener( 'click', function ( event ) {
			var hash = link.getAttribute( 'href' ) || '';
			var target = '#' === hash.charAt( 0 ) ? document.getElementById( hash.slice( 1 ) ) : null;
			if ( ! target ) {
				return;
			}
			event.preventDefault();

			// 'instant', not 'auto': 'auto' follows the page's CSS
			// scroll-behavior, so a theme or Custom CSS with
			// `html { scroll-behavior: smooth }` would still animate the jump
			// for a visitor who asked for reduced motion. A browser that
			// rejects 'instant' gets the plain jump.
			var reduce = !! ( window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches );
			if ( target.scrollIntoView ) {
				try {
					target.scrollIntoView( { behavior: reduce ? 'instant' : 'smooth', block: 'start' } );
				} catch ( e ) {
					target.scrollIntoView( true );
				}
			}

			var heading = target.querySelector( 'h2, h3' ) || target;
			if ( ! heading.hasAttribute( 'tabindex' ) ) {
				heading.setAttribute( 'tabindex', '-1' );
			}
			try {
				heading.focus( { preventScroll: true } );
			} catch ( e ) {
				heading.focus();
			}
		} );
	}

	ready( function () {
		var jumps = document.querySelectorAll( '[data-hp-apply-jump]' );
		for ( var k = 0; k < jumps.length; k++ ) {
			initApplyJump( jumps[ k ] );
		}

		var sent = document.querySelector( '[data-hp-apply-sent]' );
		if ( sent ) {
			initApplySent( sent );
		}

		var applyError = document.querySelector( '[data-hp-apply-error]' );
		if ( applyError ) {
			initApplyError( applyError );
		}

		var boards = document.querySelectorAll( '[data-hp-jobs-board]' );
		for ( var i = 0; i < boards.length; i++ ) {
			initBoard( boards[ i ] );
		}

		var forms = document.querySelectorAll( '.vakanssi-form' );
		for ( var j = 0; j < forms.length; j++ ) {
			initApplyForm( forms[ j ] );
		}
	} );

	// Elementor renders its widgets into the editor canvas (and dynamically on
	// the front end) AFTER DOMContentLoaded, so the ready() pass above never
	// sees them — which is why the listing's command bar stayed hidden in the
	// editor. Re-run the (idempotent) initialisers when Elementor reports a
	// Vakanssi widget is ready. `scope` is the widget element (a jQuery object).
	function registerElementorHooks() {
		if ( ! window.elementorFrontend || ! elementorFrontend.hooks || ! elementorFrontend.hooks.addAction ) {
			return false;
		}
		elementorFrontend.hooks.addAction( 'frontend/element_ready/vakanssi-jobs.default', function ( scope ) {
			var root = scope && scope[ 0 ] ? scope[ 0 ] : document;
			var board = root.querySelector( '[data-hp-jobs-board]' );
			if ( board ) {
				initBoard( board );
			}
		} );
		elementorFrontend.hooks.addAction( 'frontend/element_ready/vakanssi-job-apply.default', function ( scope ) {
			var root = scope && scope[ 0 ] ? scope[ 0 ] : document;
			var form = root.querySelector( '.vakanssi-form' );
			if ( form ) {
				initApplyForm( form );
			}
		} );
		return true;
	}

	// Try now (Elementor's frontend script usually loads before this dependency);
	// otherwise wait for its init event. jQuery is always present under Elementor.
	function waitForElementor() {
		if ( registerElementorHooks() ) {
			return true;
		}
		if ( window.jQuery ) {
			window.jQuery( window ).on( 'elementor/frontend/init', registerElementorHooks );
			return true;
		}
		return false;
	}

	// This script opts out of page optimizers' deferred and delayed JS
	// (LiteSpeed Cache: data-no-defer; WP Rocket: rocket_delay_js_exclusions),
	// so it can run before jQuery and Elementor, which may still be deferred or
	// delayed. Try again on every signal that scripts have since run: the
	// browser's own DOMContentLoaded and load (after deferred scripts), and
	// the events LiteSpeed and WP Rocket fire once their delayed scripts have
	// run. Keep listening until the hooks are in place, so an early, failed
	// try does not drop the later signal. A flag, not removeEventListener
	// alone, stops the retries: WP Rocket's patched removeEventListener
	// renames DOMContentLoaded and load, so removing those can silently fail.
	if ( ! waitForElementor() ) {
		var scriptsRanEvents = [ 'DOMContentLoaded', 'load', 'DOMContentLiteSpeedLoaded', 'rocket-allScriptsLoaded' ];
		var elementorWaitDone = false;
		var retry = function () {
			if ( elementorWaitDone || ! waitForElementor() ) {
				return;
			}
			elementorWaitDone = true;
			scriptsRanEvents.forEach( function ( name ) {
				window.removeEventListener( name, retry );
			} );
		};
		scriptsRanEvents.forEach( function ( name ) {
			window.addEventListener( name, retry );
		} );
	}
}() );
