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
					return closedTpl.replace( '%1$s', n ).replace( '%2$s', closed );
				}
			}
			var tpl = 1 === n
				? countEl.getAttribute( 'data-hp-count-one' )
				: countEl.getAttribute( 'data-hp-count-many' );
			return tpl ? tpl.replace( '%s', n ) : String( n );
		}

		function chipHtml( kind, label ) {
			var tpl = activeFilters ? activeFilters.getAttribute( 'data-hp-remove-label' ) : '';
			var aria = tpl ? tpl.replace( '%s', label ) : label;
			return '<span class="vakanssi-jobs-activefilter">' +
				'<span class="vakanssi-jobs-activefilter-text">' + escHtml( label ) + '</span>' +
				// has-background / has-text-color opt the control out of Twenty
				// Twenty-One's (0,3,1) button paint; see ApplicationForm::render().
				'<button type="button" class="vakanssi-jobs-activefilter-x has-background has-text-color" data-hp-clear="' + kind + '" aria-label="' + escHtml( aria ) + '">' +
				'<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true" focusable="false"><path d="M18 6 6 18M6 6l12 12"></path></svg>' +
				'</button></span>';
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
			activeFilters.innerHTML = html;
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
			}
			if ( countEl ) {
				// While other pages are still arriving neither the partial tally
				// nor the server total is true; say nothing until it is.
				if ( 'loading' === extraState ) {
					countEl.textContent = '';
				} else if ( active ) {
					countEl.textContent = countText( shown, shownClosed );
				} else {
					countEl.textContent = serverCount;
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
				if ( 'dept' === kind && deptSelect ) {
					deptSelect.value = '';
					state.dept = '';
				} else if ( 'remote' === kind && remoteToggle ) {
					remoteToggle.checked = false;
					state.remote = false;
				}
				apply();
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

		form.addEventListener( 'submit', function () {
			var btn = form.querySelector( '.vakanssi-apply-button' );
			if ( ! btn || btn.disabled ) {
				return;
			}
			var busyText = btn.getAttribute( 'data-hp-busy-text' );
			btn.setAttribute( 'data-hp-idle-text', btn.textContent );
			btn.disabled = true;
			if ( busyText ) {
				btn.textContent = busyText;
			}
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
	if ( ! registerElementorHooks() && window.jQuery ) {
		window.jQuery( window ).on( 'elementor/frontend/init', registerElementorHooks );
	}
}() );
