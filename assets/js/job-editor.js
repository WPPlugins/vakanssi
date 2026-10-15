/**
 * Job details meta box (editor): progressive disclosure, section tabs, and a
 * live Google-for-Jobs readiness checklist.
 *
 * Progressive disclosure — declarative toggles only: elements carry
 * `data-hp-workplace`, `data-hp-salary`, and/or `data-hp-location` attributes
 * whose value is a space-separated list of the #vakanssi_workplace /
 * #vakanssi_salary_mode / #vakanssi_location_term values that keep them
 * visible. This file never hardcodes a field list and never sets `disabled` or
 * clears a value — hidden fields still submit (see job-editor.css for the
 * hiding rule and JobFields::render_meta_box() for why that is intentional).
 *
 * Tabs — the 3 section panels ([data-hp-panel]) are shown one at a time; the
 * inactive ones are pre-hidden server-side with the same `vakanssi-hidden`
 * class (gated on `body.js`), so with no JS every panel is simply visible and
 * still submits. Their inputs are display:none when inactive, never disabled,
 * so they submit regardless of which tab is open.
 *
 * Readiness — mirrors the *field-level* rules of the PHP JobEligibility class
 * (KEEP IN SYNC with src/Modules/Jobs/JobEligibility.php) so the checklist
 * updates as you type; the post-level checks it can't recompute (description,
 * publish/password state, built-in apply path) come from the localized
 * `window.vakanssiJobEditor.snapshot`.
 *
 * Safe to run more than once (idempotent) and uses document-level delegation
 * because Gutenberg can relocate the meta-box DOM after this file first runs.
 */
( function () {
	'use strict';

	// Inline SVGs (stroke, currentColor) for the readiness checklist. Kept as
	// constants so renderReadiness() stays readable.
	var CHECK = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M5 13l4 4L19 7"/></svg>';
	var DOT = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round"><path d="M12 8v4"/><circle cx="12" cy="16" r="0.6" fill="currentColor" stroke="none"/></svg>';
	var DASH = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M7 12h10"/></svg>';
	var CIRCLE_CHECK = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M8.5 12.5l2.4 2.4 4.6-5"/></svg>';
	var ALERT = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 8v4.5"/><circle cx="12" cy="16" r="0.6" fill="currentColor" stroke="none"/></svg>';

	// Once eligible the checklist collapses to a one-line confirmation; this
	// remembers a manual "Show checks" reveal until eligibility is lost again.
	var readinessExpanded = false;

	function cfg() {
		return window.vakanssiJobEditor || { snapshot: {}, i18n: {} };
	}

	function esc( s ) {
		return String( null == s ? '' : s ).replace( /&/g, '&amp;' ).replace( /</g, '&lt;' ).replace( />/g, '&gt;' );
	}

	function fieldVal( id ) {
		var el = document.getElementById( id );
		return el ? String( el.value ).trim() : '';
	}

	/* ---------- progressive disclosure (unchanged behaviour) ---------- */

	function hasToken( attrValue, value ) {
		if ( ! attrValue ) {
			return false;
		}
		var tokens = attrValue.split( /\s+/ );
		for ( var i = 0; i < tokens.length; i++ ) {
			if ( tokens[ i ] === value ) {
				return true;
			}
		}
		return false;
	}

	function toggle( attr, value ) {
		var elements = document.querySelectorAll( '[' + attr + ']' );
		for ( var i = 0; i < elements.length; i++ ) {
			var el = elements[ i ];
			if ( hasToken( el.getAttribute( attr ), value ) ) {
				el.classList.remove( 'vakanssi-hidden' );
			} else {
				el.classList.add( 'vakanssi-hidden' );
			}
		}
	}

	function syncMinLabel( mode ) {
		var label = document.querySelector( '[data-label-exact][data-label-range]' );
		if ( ! label ) {
			return;
		}
		var text = 'range' === mode ? label.getAttribute( 'data-label-range' ) : label.getAttribute( 'data-label-exact' );
		if ( text ) {
			label.textContent = text;
		}
	}

	function sync() {
		var workplace = document.getElementById( 'vakanssi_workplace' );
		var salaryMode = document.getElementById( 'vakanssi_salary_mode' );
		var locationTerm = document.getElementById( 'vakanssi_location_term' );

		if ( workplace ) {
			toggle( 'data-hp-workplace', workplace.value );
		}
		if ( salaryMode ) {
			toggle( 'data-hp-salary', salaryMode.value );
			syncMinLabel( salaryMode.value );
		}
		if ( locationTerm ) {
			toggle( 'data-hp-location', locationTerm.value );
		}
	}

	// Fills the country select from the picked location term's data-country,
	// but only when the country field is currently empty — the job's own saved
	// country stays authoritative, and this only ever offers a convenience
	// default on top of it.
	function fillCountryFromLocation( select ) {
		var country = document.getElementById( 'vakanssi_country' );
		if ( ! country || country.value ) {
			return;
		}
		var option = select.options[ select.selectedIndex ];
		var code = option ? option.getAttribute( 'data-country' ) : null;
		if ( code ) {
			country.value = code;
		}
	}

	/* ---------- section tabs ---------- */

	function initTabs() {
		var tablist = document.querySelector( '.vakanssi-jf__tabs' );
		if ( ! tablist ) {
			return;
		}
		var tabs = [].slice.call( tablist.querySelectorAll( '.vakanssi-jf__tab' ) );

		function activate( tab, focus ) {
			tabs.forEach( function ( t ) {
				var selected = t === tab;
				t.setAttribute( 'aria-selected', selected ? 'true' : 'false' );
				t.tabIndex = selected ? 0 : -1;
				t.classList.toggle( 'is-active', selected );
				var panel = document.getElementById( t.getAttribute( 'aria-controls' ) );
				if ( panel ) {
					panel.classList.toggle( 'vakanssi-hidden', ! selected );
					if ( selected ) {
						panel.removeAttribute( 'hidden' );
					} else {
						panel.setAttribute( 'hidden', '' );
					}
				}
			} );
			if ( focus ) {
				tab.focus();
			}
		}

		tablist.addEventListener( 'click', function ( e ) {
			var t = e.target.closest( '.vakanssi-jf__tab' );
			if ( t ) {
				activate( t, false );
			}
		} );

		tablist.addEventListener( 'keydown', function ( e ) {
			var i = tabs.indexOf( document.activeElement );
			if ( i < 0 ) {
				return;
			}
			var n = -1;
			if ( 'ArrowRight' === e.key || 'ArrowDown' === e.key ) {
				n = ( i + 1 ) % tabs.length;
			} else if ( 'ArrowLeft' === e.key || 'ArrowUp' === e.key ) {
				n = ( i - 1 + tabs.length ) % tabs.length;
			} else if ( 'Home' === e.key ) {
				n = 0;
			} else if ( 'End' === e.key ) {
				n = tabs.length - 1;
			}
			if ( n >= 0 ) {
				e.preventDefault();
				activate( tabs[ n ], true );
			}
		} );

		// Normalise initial state (adds the ARIA `hidden` attribute the server
		// markup omits so it degrades without JS).
		activate( tablist.querySelector( '.vakanssi-jf__tab.is-active' ) || tabs[ 0 ], false );
	}

	/* ---------- live readiness checklist ---------- */

	// Field-level checks — mirror of JobEligibility::evaluate(). Each item's
	// `tab` maps a failing required check to a tab dot; `req` marks it as gating
	// eligibility (optional items never count against the total).
	function checks() {
		var t = cfg().i18n || {};
		var s = cfg().snapshot || {};
		var items = [];

		items.push( { key: 'desc', tab: null, req: true, ok: !! s.description, title: t.descTitle, sub: s.description ? t.descOk : t.descTodo } );

		var workplace = fieldVal( 'vakanssi_workplace' );
		var locOk;
		var locSub;
		if ( 'remote' === workplace ) {
			locOk = '' !== fieldVal( 'vakanssi_remote_countries' );
			locSub = locOk ? t.locOk : t.locTodoCountries;
		} else {
			var country = fieldVal( 'vakanssi_country' );
			var city = fieldVal( 'vakanssi_locality' );
			locOk = '' !== country && '' !== city;
			locSub = locOk ? t.locOk : ( ! country && ! city ? t.locTodoBoth : ( ! country ? t.locTodoCountry : t.locTodoCity ) );
		}
		items.push( { key: 'loc', tab: 'workplace', req: true, ok: locOk, title: t.locTitle, sub: locSub } );

		var applyOk = '' !== fieldVal( 'vakanssi_apply_url' ) || !! s.builtinApply;
		items.push( { key: 'apply', tab: 'app', req: true, ok: applyOk, title: t.applyTitle, sub: applyOk ? t.applyOk : t.applyTodo } );

		var mode = fieldVal( 'vakanssi_salary_mode' );
		if ( 'hidden' === mode ) {
			items.push( { key: 'salary', tab: 'comp', req: false, ok: true, title: t.salTitle, sub: t.salHidden } );
		} else {
			var cur = fieldVal( 'vakanssi_salary_currency' );
			var min = fieldVal( 'vakanssi_salary_min' );
			var max = fieldVal( 'vakanssi_salary_max' );
			var salOk = '' !== cur && '' !== min && ( 'range' !== mode || ( '' !== max && parseFloat( min ) <= parseFloat( max ) ) );
			items.push( { key: 'salary', tab: 'comp', req: true, ok: salOk, title: t.salTitle, sub: salOk ? t.salOk : t.salTodo } );
		}

		var vt = fieldVal( 'vakanssi_valid_through' );
		if ( vt ) {
			var expired = new Date( vt + 'T23:59:59' ) < new Date();
			items.push( { key: 'close', tab: 'app', req: expired, ok: ! expired, title: t.closeTitle, sub: expired ? t.closeTodo : t.closeOk } );
		}

		if ( ! s.published ) {
			items.push( { key: 'pub', tab: null, req: true, ok: false, title: t.pubTitle, sub: t.pubTodo } );
		}
		if ( false === s.passwordOk ) {
			items.push( { key: 'pw', tab: null, req: true, ok: false, title: t.pwTitle, sub: t.pwTodo } );
		}

		return items;
	}

	function renderReadiness() {
		var host = document.querySelector( '[data-hp-readiness]' );
		if ( ! host ) {
			return;
		}
		var t = cfg().i18n || {};
		var items = checks();
		var required = items.filter( function ( i ) {
			return i.req;
		} );
		var done = required.filter( function ( i ) {
			return i.ok;
		} ).length;
		var allOk = done === required.length;

		// Leaving the eligible state re-arms the collapse for the next time it
		// is reached (so re-completing always folds back to the confirmation).
		if ( ! allOk ) {
			readinessExpanded = false;
		}

		// Compare against the previous render to flag rows that just went from
		// incomplete to done — those get a one-shot "pop" (see job-editor.css).
		var prev = renderReadiness._prev || {};
		var next = {};

		var li = items.map( function ( i ) {
			next[ i.key ] = i.ok;
			var cls = i.req ? ( i.ok ? 'is-done' : 'is-todo' ) : 'is-opt';
			// Optional rows read as "not counted" (dash), never as done: they
			// are excluded from the total, so a check would overstate progress.
			var icon = i.req ? ( i.ok ? CHECK : DOT ) : DASH;
			// Only a row whose field lives in one of this box's tabs becomes a
			// button. Description and Published have no field here, and both of
			// their targets are permanently on screen, so a jump to them moves
			// nothing: an affordance with no perceptible result is a lie.
			var jump = ! i.ok && i.req && i.tab ? ' data-hp-rd-goto="' + esc( i.tab ) + '"' : '';
			var justDone = i.ok && false === prev[ i.key ];
			var inner = '<span class="vakanssi-rd__ic" aria-hidden="true">' + icon + '</span>' +
				'<span class="vakanssi-rd__tx"><b>' + esc( i.title ) + '</b><span class="vakanssi-rd__sub">' + esc( i.sub ) + '</span></span>';
			var itemCls = 'vakanssi-rd__item ' + cls + ( justDone ? ' is-just-done' : '' );
			if ( jump ) {
				return '<li><button type="button" class="' + itemCls + '"' + jump +
					' aria-label="' + esc( i.title + ', ' + i.sub ) + '">' + inner + '</button></li>';
			}
			return '<li class="' + itemCls + '">' + inner + '</li>';
		} ).join( '' );
		renderReadiness._prev = next;

		var pct = required.length ? Math.round( done / required.length * 100 ) : 100;
		var countTmpl = esc( t.progress || '%1$s / %2$s' );
		var count = countTmpl.replace( '%1$s', '<b>' + done + '</b>' ).replace( '%2$s', String( required.length ) );
		var stateIcon = allOk ? CIRCLE_CHECK : ALERT;
		var cls = 'vakanssi-rd' + ( allOk ? ' is-ok' : '' ) + ( allOk && ! readinessExpanded ? ' is-collapsed' : '' );

		host.innerHTML = '<div class="' + cls + '">' +
			'<div class="vakanssi-rd__hd">' +
				'<div class="vakanssi-rd__row1">' +
					'<span class="vakanssi-rd__icon" aria-hidden="true">' + stateIcon + '</span>' +
					'<span class="vakanssi-rd__title">' + esc( t.title ) + '</span>' +
					'<span class="vakanssi-rd__badge">' + stateIcon + '<span>' + esc( allOk ? t.eligible : t.withheld ) + '</span></span>' +
				'</div>' +
				'<div class="vakanssi-rd__meter">' +
					'<div class="vakanssi-rd__track"><div class="vakanssi-rd__fill" style="inline-size:' + pct + '%"></div></div>' +
					'<span class="vakanssi-rd__count">' + count + '</span>' +
				'</div>' +
			'</div>' +
			'<ul class="vakanssi-rd__list">' + li + '</ul>' +
			'<div class="vakanssi-rd__done">' +
				'<span class="vakanssi-rd__icon" aria-hidden="true">' + CIRCLE_CHECK + '</span>' +
				'<span class="vakanssi-rd__done-tx"><b>' + esc( t.eligible ) + '.</b> ' + esc( t.eligibleSub || '' ) + '</span>' +
				'<button type="button" class="vakanssi-rd__toggle" data-hp-rd-show>' + esc( t.showChecks || '' ) + '</button>' +
			'</div>' +
		'</div>';

		[ 'workplace', 'comp', 'app' ].forEach( function ( tab ) {
			var bad = items.some( function ( i ) {
				return i.tab === tab && i.req && ! i.ok;
			} );
			var dot = document.querySelector( '.vakanssi-jf__tab[data-hp-tab="' + tab + '"] .vakanssi-jf__tabdot' );
			if ( dot ) {
				dot.className = 'vakanssi-jf__tabdot ' + ( bad ? 'is-todo' : 'is-ok' );
			}
		} );
	}

	// A readiness row jumps to the tab that holds the field to fix, then focuses
	// its first visible control — the recovery path the flat list never had.
	function gotoReadinessTab( key ) {
		var tabBtn = document.querySelector( '.vakanssi-jf__tab[data-hp-tab="' + key + '"]' );
		if ( tabBtn ) {
			tabBtn.click();
		}
		var panel = document.querySelector( '[data-hp-panel="' + key + '"]' );
		if ( ! panel ) {
			return;
		}
		var fields = panel.querySelectorAll( 'input:not([type="hidden"]), select, textarea' );
		for ( var i = 0; i < fields.length; i++ ) {
			if ( null !== fields[ i ].offsetParent ) {
				fields[ i ].focus();
				break;
			}
		}
	}

	/* ---------- init + delegation ---------- */

	function init() {
		sync();
		initTabs();
		renderReadiness();
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}

	document.addEventListener( 'change', function ( e ) {
		if ( ! e.target ) {
			return;
		}
		if ( 'vakanssi_workplace' === e.target.id || 'vakanssi_salary_mode' === e.target.id || 'vakanssi_location_term' === e.target.id ) {
			sync();
		}
		if ( 'vakanssi_location_term' === e.target.id ) {
			fillCountryFromLocation( e.target );
		}
		if ( e.target.closest && e.target.closest( '.vakanssi-jf' ) ) {
			renderReadiness();
		}
	} );

	// Text/number fields update the checklist as you type.
	document.addEventListener( 'input', function ( e ) {
		if ( e.target && e.target.closest && e.target.closest( '.vakanssi-jf' ) ) {
			renderReadiness();
		}
	} );

	// Readiness actions: jump to the tab of an incomplete row, or reveal the
	// checks again after the eligible state has collapsed them.
	document.addEventListener( 'click', function ( e ) {
		if ( ! e.target || ! e.target.closest ) {
			return;
		}
		var goto = e.target.closest( '[data-hp-rd-goto]' );
		if ( goto ) {
			gotoReadinessTab( goto.getAttribute( 'data-hp-rd-goto' ) );
			return;
		}
		if ( e.target.closest( '[data-hp-rd-show]' ) ) {
			readinessExpanded = true;
			renderReadiness();
		}
	} );
}() );
