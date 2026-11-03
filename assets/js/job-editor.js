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
 * Readiness — mirrors the rules of the PHP JobEligibility class (KEEP IN SYNC
 * with src/Modules/Jobs/JobEligibility.php) so the checklist updates as you
 * type. Field rules read the meta box. Title and description are read live
 * from the block editor's `core/editor` store (or the classic editor's
 * fields) and measured by `visibleText()`, a port of the server's
 * JobEligibility::visible_text(); tests/fixtures/job-readiness-rules.json is
 * the case list both sides are tested against. While the body is unchanged
 * since load, the description row shows the server's own verdict (see
 * bodyUnchanged()). Published comes from the editor's
 * SAVED status, so it turns green when the publish has happened, not on the
 * click. The page-load `window.vakanssiJobEditor.snapshot` is the fallback
 * when no editor is readable, and the only source of the built-in apply path.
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
		return window.vakanssiJobEditor || { snapshot: {}, i18n: {}, rules: {} };
	}

	function esc( s ) {
		return String( null == s ? '' : s ).replace( /&/g, '&amp;' ).replace( /</g, '&lt;' ).replace( />/g, '&gt;' );
	}

	function fieldVal( id ) {
		var el = document.getElementById( id );
		return el ? String( el.value ).trim() : '';
	}

	// The city the save will store, read the way JobFields::save() reads it:
	// a picked location is its own name, "+ Add a new location…" is the
	// typed name, and an empty picker is no city. The typed field is only
	// read when the picker asks for it (or there is no picker at all).
	function locationCity() {
		var picker = document.getElementById( 'vakanssi_location_term' );
		if ( ! picker || '__new' === picker.value ) {
			return fieldVal( 'vakanssi_locality' );
		}
		if ( '' === picker.value ) {
			return '';
		}
		var option = picker.options[ picker.selectedIndex ];
		return option ? String( option.textContent ).trim() : '';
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

	/* ---------- shared rules: port of JobEligibility::rule_text() ---------- */

	// C isspace() on one byte, as php_strip_tags_ex() tests the character
	// after a `<`. A multibyte character is never a space there.
	function isCSpace( ch ) {
		return ' ' === ch || '\t' === ch || '\n' === ch || '\r' === ch || '\x0B' === ch || '\f' === ch;
	}

	// A line-by-line port of PHP's php_strip_tags_ex() with no allowed tags
	// (PHP 8.4, ext/standard/string.c): the state machine behind strip_tags(),
	// which wp_strip_all_tags() calls. A regex is not equivalent: strip_tags()
	// keeps `a < b`, honours quotes inside a tag, drops an unterminated tag or
	// comment to the end of the string, and treats `<!-- wp:paragraph -->` as
	// a comment. Every special character is ASCII, so walking UTF-16 code
	// units sees the same decisions PHP makes walking UTF-8 bytes.
	function stripTags( str ) {
		var out = '';
		var state = 0;
		var depth = 0;
		var inQ = '';
		var lc = '';
		var br = 0;
		var isXml = false;
		var n = str.length;
		var p = 0;
		var c;
		var prev;

		while ( p < n ) {
			c = str.charAt( p );
			prev = p > 0 ? str.charAt( p - 1 ) : '';

			if ( 0 === state ) {
				if ( '\0' === c ) {
					// Dropped.
				} else if ( '<' === c ) {
					if ( ! inQ ) {
						if ( isCSpace( str.charAt( p + 1 ) ) ) {
							out += c;
						} else {
							lc = '<';
							state = 1;
						}
					}
				} else if ( '>' === c ) {
					if ( depth ) {
						depth--;
					} else if ( ! inQ ) {
						out += c;
					}
				} else {
					out += c;
				}
			} else if ( 1 === state ) {
				if ( '<' === c ) {
					if ( ! inQ && ! isCSpace( str.charAt( p + 1 ) ) ) {
						depth++;
					}
				} else if ( '>' === c ) {
					if ( depth ) {
						depth--;
					} else if ( ! inQ ) {
						lc = '>';
						if ( ! ( isXml && '-' === prev ) ) {
							inQ = '';
							state = 0;
							isXml = false;
						}
					}
				} else if ( '"' === c || "'" === c ) {
					if ( p > 0 && ( ! inQ || c === inQ ) ) {
						inQ = inQ ? '' : c;
					}
				} else if ( '!' === c && '<' === prev ) {
					state = 3;
					lc = c;
				} else if ( '?' === c && '<' === prev ) {
					br = 0;
					state = 2;
				}
			} else if ( 2 === state ) {
				if ( '(' === c ) {
					if ( '"' !== lc && "'" !== lc ) {
						lc = '(';
						br++;
					}
				} else if ( ')' === c ) {
					if ( '"' !== lc && "'" !== lc ) {
						lc = ')';
						br--;
					}
				} else if ( '>' === c ) {
					if ( depth ) {
						depth--;
					} else if ( ! inQ && ! br && '"' !== lc && '?' === prev ) {
						inQ = '';
						state = 0;
					}
				} else if ( '"' === c || "'" === c ) {
					if ( p > 0 && '\\' !== prev ) {
						if ( lc === c ) {
							lc = '';
						} else if ( '\\' !== lc ) {
							lc = c;
						}
						if ( ! inQ || c === inQ ) {
							inQ = inQ ? '' : c;
						}
					}
				} else if ( ( 'l' === c || 'L' === c ) && p > 4 && /^<\?xm$/i.test( str.substr( p - 4, 4 ) ) && '?' === str.charAt( p - 3 ) && '<' === str.charAt( p - 4 ) ) {
					state = 1;
					isXml = true;
				}
			} else if ( 3 === state ) {
				if ( '>' === c ) {
					if ( depth ) {
						depth--;
					} else if ( ! inQ ) {
						inQ = '';
						state = 0;
					}
				} else if ( '"' === c || "'" === c ) {
					if ( p > 0 && '\\' !== prev && ( ! inQ || c === inQ ) ) {
						inQ = inQ ? '' : c;
					}
				} else if ( '-' === c ) {
					if ( p >= 2 && '-' === prev && '!' === str.charAt( p - 2 ) ) {
						state = 4;
					}
				} else if ( ( 'e' === c || 'E' === c ) && p > 6 && /^doctyp$/i.test( str.substr( p - 6, 6 ) ) ) {
					state = 1;
				}
			} else if ( '>' === c && ! inQ && p >= 2 && '-' === prev && '-' === str.charAt( p - 2 ) ) {
				// State 4, inside <!-- -->: ends at the first `-->`.
				inQ = '';
				state = 0;
			}
			p++;
		}

		return out;
	}

	// PHP trim() with its default character list.
	function phpTrim( str ) {
		return str.replace( /^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, '' );
	}

	// JobEligibility::rule_text(): trim( wp_strip_all_tags( $html ) ).
	function ruleText( html ) {
		var str = String( undefined === html || null === html ? '' : html ).replace( /<(script|style)[^>]*?>[\s\S]*?<\/\1>/gi, '' );
		return phpTrim( stripTags( str ) );
	}

	// The code points html_entity_decode() decodes a numeric entity to under
	// ENT_HTML5 (unicode_cp_is_allowed() in ext/standard/html.c, minus U+000D).
	function cpAllowed( cp ) {
		return ( cp >= 0x20 && cp <= 0x7e ) ||
			( cp >= 0x09 && cp <= 0x0c && 0x0b !== cp ) ||
			( cp >= 0xa0 && cp <= 0xd7ff ) ||
			( cp >= 0xe000 && cp <= 0x10ffff && cp % 0x10000 < 0xfffe && ( cp < 0xfdd0 || cp > 0xfdef ) );
	}

	var entityDecoder = null;

	// html_entity_decode( $s, ENT_QUOTES | ENT_HTML5, 'UTF-8' ): only
	// `&name;`, `&#n;` and `&#xh;` with the semicolon, left to right, never
	// re-decoding a result. A named entity is resolved by the browser's own
	// HTML5 table; a browser's legacy prefix match ("&notit;" read as "¬it;")
	// is refused, because PHP requires the whole name.
	function decodeEntities( str ) {
		return str.replace( /&(#[xX][0-9a-fA-F]+|#[0-9]+|[A-Za-z0-9]+);/g, function ( match, body ) {
			if ( '#' === body.charAt( 0 ) ) {
				var hex = 'x' === body.charAt( 1 ) || 'X' === body.charAt( 1 );
				var cp = parseInt( body.slice( hex ? 2 : 1 ), hex ? 16 : 10 );
				return isNaN( cp ) || cp > 0x10ffff || ! cpAllowed( cp ) ? match : String.fromCodePoint( cp );
			}
			entityDecoder = entityDecoder || document.createElement( 'textarea' );
			entityDecoder.innerHTML = match;
			var out = entityDecoder.value;
			return out !== match && Array.from( out ).length <= 2 ? out : match;
		} );
	}

	// JobEligibility::visible_text(): rule text, entities decoded, every run
	// of JobEligibility::SPACE_CLASS squeezed to one space, then trimmed.
	function visibleText( html ) {
		return decodeEntities( ruleText( html ) )
			.replace( /[ \t\n\v\f\r\u00a0\u1680\u2000-\u200b\u2028\u2029\u202f\u205f\u3000\ufeff]+/g, ' ' )
			.replace( /^ +| +$/g, '' );
	}

	// JobEligibility::text_key(): the visible text with every space removed,
	// an identity for "unchanged", never a measure.
	function textKey( html ) {
		return visibleText( html ).replace( / /g, '' );
	}

	// JobEligibility::has_title().
	function hasTitle( title ) {
		return '' !== visibleText( title );
	}

	// JobEligibility::has_description(): mb_strlen() counts code points, which
	// Array.from() does too (String#length would count an emoji twice).
	function hasDescription( content, excerpt ) {
		var text = visibleText( content );
		if ( '' === text ) {
			text = visibleText( excerpt );
		}
		var min = parseInt( ( cfg().rules || {} ).minDescription, 10 );
		return Array.from( text ).length >= ( isNaN( min ) ? 30 : min );
	}

	/* ---------- the post being edited ---------- */

	// The block editor's store, only on a block editor screen: a plugin can
	// load wp-data on the classic screen too, where that store is not this post.
	function blockEditorStore() {
		if ( ! document.body || ! document.body.classList.contains( 'block-editor-page' ) ) {
			return null;
		}
		var data = window.wp && window.wp.data;
		var store = data && 'function' === typeof data.select ? data.select( 'core/editor' ) : null;
		return store && 'function' === typeof store.getEditedPostContent ? store : null;
	}

	function classicContent() {
		var mce = window.tinymce && 'function' === typeof window.tinymce.get ? window.tinymce.get( 'content' ) : null;
		if ( mce && ! mce.isHidden() ) {
			// The Visual tab holds the body with paragraphs added and nothing
			// between them (WordPress starts TinyMCE with indent off), so
			// "<p>A</p><p>B</p>" would read "AB". removep() is the transform
			// WordPress itself applies on save and on switching to Text, so
			// the body measured here is the body that will be saved.
			var html = mce.getContent();
			var editor = window.wp && window.wp.editor;
			return editor && 'function' === typeof editor.removep
				? editor.removep( html )
				: html.replace( /<\/p>\s*/gi, '</p>\n\n' ).replace( /<br\s*\/?>/gi, '\n' );
		}
		var area = document.getElementById( 'content' );
		return area ? area.value : null;
	}

	// While the body and excerpt read the same as when the page was served,
	// the server's verdict on the description is used: the snapshot,
	// JobEligibility::description_publishes(), which also knows what
	// shortcode tags, synced patterns and the excerpt fallback publish. Once
	// either is edited the shared rule takes over. "The same" is compared on
	// textKey(), the visible text with every space removed, because the same
	// stored body arrives with different separators: the classic editor's
	// Visual and Text tabs, removep() on a body stored as `<p>A</p><p>B</p>`
	// or `A<br>B`, a block re-serialising itself, a re-encoded entity.
	function bodyUnchanged( state ) {
		var s = cfg().snapshot || {};
		return 'string' === typeof s.bodyKey && 'string' === typeof s.excerptKey &&
			textKey( state.content ) === s.bodyKey && textKey( state.excerpt ) === s.excerptKey;
	}

	function descriptionOk( post ) {
		if ( null === post.content || bodyUnchanged( post ) ) {
			return !! ( cfg().snapshot || {} ).description;
		}
		return hasDescription( post.content, post.excerpt );
	}

	// What the checklist measures right now. `null` fields fall back to the
	// page-load snapshot.
	function postState() {
		var s = cfg().snapshot || {};
		var state = {
			title: null,
			content: null,
			excerpt: null,
			published: !! s.published,
			passwordOk: false !== s.passwordOk,
		};
		var store = blockEditorStore();
		if ( store ) {
			// Before the editor has loaded the post, every attribute reads as
			// empty: keep the snapshot rather than flash "Add a title".
			if ( 'function' === typeof store.getCurrentPostId && ! store.getCurrentPostId() ) {
				return state;
			}
			try {
				state.title = String( store.getEditedPostAttribute( 'title' ) || '' );
				state.content = String( store.getEditedPostContent() || '' );
				state.excerpt = String( store.getEditedPostAttribute( 'excerpt' ) || '' );
				// The SAVED status: "Published" is true once the publish has
				// gone through, not while the request is in flight.
				state.published = 'publish' === store.getCurrentPostAttribute( 'status' );
				state.passwordOk = '' === String( store.getEditedPostAttribute( 'password' ) || '' );
			} catch ( err ) {
				// Store not ready yet: keep the snapshot for this render.
				state.title = null;
				state.content = null;
				state.excerpt = null;
			}
			return state;
		}
		var title = document.getElementById( 'title' );
		var content = classicContent();
		if ( title && null !== content ) {
			var excerpt = document.getElementById( 'excerpt' );
			state.title = title.value;
			state.content = content;
			state.excerpt = excerpt ? excerpt.value : '';
		}
		return state;
	}

	/* ---------- live readiness checklist ---------- */

	// Whether a Y-m-d closing date has passed, judged like
	// JobEligibility::is_expired(): the job stays open through the end of that
	// day in the SITE's time zone. The browser's own zone can be a day off (an
	// editor in Bangkok on a Helsinki site), so today's date comes from the
	// site's UTC offset the server hands over (JobFields::localize_readiness()).
	// Without it, or for a value that is not Y-m-d, keep the browser's end of
	// day as before.
	function closingDatePassed( vt ) {
		var offset = ( cfg().rules || {} ).siteUtcOffset;
		if ( 'number' === typeof offset && isFinite( offset ) && /^\d{4}-\d{2}-\d{2}$/.test( vt ) ) {
			var siteToday = new Date( Date.now() + ( offset * 1000 ) ).toISOString().slice( 0, 10 );
			return vt < siteToday;
		}
		return new Date( vt + 'T23:59:59' ) < new Date();
	}

	// Mirror of JobEligibility::evaluate(). Each item's `tab` maps a failing
	// required check to a tab dot; `req` marks it as gating eligibility
	// (optional items never count against the total).
	function checks() {
		var t = cfg().i18n || {};
		var s = cfg().snapshot || {};
		var post = postState();
		var items = [];

		var titleOk = null === post.title ? false !== s.title : hasTitle( post.title );
		items.push( { key: 'title', tab: null, req: true, ok: titleOk, title: t.titleTitle, sub: titleOk ? t.titleOk : t.titleTodo } );

		var descOk = descriptionOk( post );
		items.push( { key: 'desc', tab: null, req: true, ok: descOk, title: t.descTitle, sub: descOk ? t.descOk : t.descTodo } );

		var workplace = fieldVal( 'vakanssi_workplace' );
		var locOk;
		var locSub;
		if ( 'remote' === workplace ) {
			locOk = '' !== fieldVal( 'vakanssi_remote_countries' );
			locSub = locOk ? t.locOk : t.locTodoCountries;
		} else {
			var country = fieldVal( 'vakanssi_country' );
			var city = locationCity();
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
			var expired = closingDatePassed( vt );
			items.push( { key: 'close', tab: 'app', req: expired, ok: ! expired, title: t.closeTitle, sub: expired ? t.closeTodo : t.closeOk } );
		}

		if ( ! post.published ) {
			items.push( { key: 'pub', tab: null, req: true, ok: false, title: t.pubTitle, sub: t.pubTodo } );
		}
		if ( ! post.passwordOk ) {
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

	/* ---------- keeping the checklist live ---------- */

	// The verdict last rendered, so an editor change that moves no check (a
	// cursor move, a selection, typing past the minimum) costs no re-render.
	var lastVerdict = null;
	var pending = null;

	function verdict() {
		var post = postState();
		return [
			null === post.title ? '' : hasTitle( post.title ),
			descriptionOk( post ),
			post.published,
			post.passwordOk,
		].join( '|' );
	}

	function refreshFromEditor() {
		pending = null;
		var next = verdict();
		if ( next !== lastVerdict ) {
			lastVerdict = next;
			renderReadiness();
		}
	}

	// The block editor's store notifies on every change, keystrokes and
	// selection included; serializing the post on each one would be wasteful,
	// so changes are coalesced.
	function scheduleRefresh() {
		if ( null === pending ) {
			pending = window.setTimeout( refreshFromEditor, 150 );
		}
	}

	function watchClassicMce( editor ) {
		if ( editor && 'content' === editor.id && 'function' === typeof editor.on ) {
			editor.on( 'input keyup change SetContent Undo Redo', scheduleRefresh );
		}
	}

	function watchEditor() {
		var data = window.wp && window.wp.data;
		if ( blockEditorStore() && data && 'function' === typeof data.subscribe ) {
			data.subscribe( scheduleRefresh );
			return;
		}

		// Classic editor: the title and Text-tab fields fire `input`
		// (delegated below); the Visual tab is TinyMCE, which fires its own.
		if ( window.tinymce && 'function' === typeof window.tinymce.get ) {
			watchClassicMce( window.tinymce.get( 'content' ) );
		}
		if ( window.jQuery ) {
			window.jQuery( document ).on( 'tinymce-editor-init', function ( event, editor ) {
				watchClassicMce( editor );
			} );
		}
	}

	/* ---------- init + delegation ---------- */

	function init() {
		sync();
		initTabs();
		lastVerdict = verdict();
		renderReadiness();
		watchEditor();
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

	// Text/number fields update the checklist as you type, and so do the
	// classic editor's title, Text-tab body and excerpt.
	document.addEventListener( 'input', function ( e ) {
		if ( e.target && e.target.closest && e.target.closest( '.vakanssi-jf' ) ) {
			renderReadiness();
		} else if ( e.target && ( 'title' === e.target.id || 'content' === e.target.id || 'excerpt' === e.target.id ) ) {
			scheduleRefresh();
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
