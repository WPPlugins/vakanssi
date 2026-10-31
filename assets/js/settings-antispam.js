/**
 * Anti-spam settings: collapse the providers that are not selected, and run a
 * real challenge so "Test these keys" can prove the pair actually works.
 *
 * The keys cannot be checked any other way. Posting the secret with a dummy
 * token returns the same "invalid token" answer for a correct and an incorrect
 * secret on every challenge service, so only a genuine token obtained from the
 * provider's own widget proves the site key and secret key belong together.
 * That is why this file exists at all.
 *
 * This file names no vendor. Each provider the build registers describes its
 * own widget to PHP (SpamProviderResolver::widget_scripts()): the script to
 * load, the global the vendor API lands on, and which of two call shapes drives
 * it. Everything below is keyed by the provider id the server supplied.
 */
( function () {
	'use strict';

	var strings = window.vakanssiAntispam || {};

	// Supplied by PHP from the registered providers, rather than a map
	// baked in here, so this file names no endpoint the site does not use.
	// Shape: { <provider id>: { src, global, mode } }.
	var VENDOR = strings.vendors || {};
	var loaded = {};

	/**
	 * The vendor API object for a provider, if its script has landed.
	 *
	 * @param {string} provider Provider id.
	 * @return {Object|undefined} The global the descriptor points at.
	 */
	function vendorApi( provider ) {
		var spec = VENDOR[ provider ];
		return spec && spec.global ? window[ spec.global ] : undefined;
	}

	function ready( fn ) {
		if ( 'loading' !== document.readyState ) {
			fn();
		} else {
			document.addEventListener( 'DOMContentLoaded', fn );
		}
	}

	function loadScript( src ) {
		if ( loaded[ src ] ) {
			return loaded[ src ];
		}
		loaded[ src ] = new Promise( function ( resolve, reject ) {
			var s = document.createElement( 'script' );
			s.src = src;
			s.async = true;
			s.onload = resolve;
			s.onerror = function () {
				reject( new Error( 'script' ) );
			};
			document.head.appendChild( s );
		} );
		return loaded[ src ];
	}

	/**
	 * Drop a previously rendered challenge widget, if there is one.
	 *
	 * @param {string}      provider Provider id.
	 * @param {HTMLElement} mount    The element the widget was rendered into.
	 */
	function removeWidget( provider, mount ) {
		var id = mount.dataset.widgetId;
		if ( ! id ) {
			return;
		}
		var api = vendorApi( provider );
		try {
			if ( api && 'function' === typeof api.remove ) {
				api.remove( id );
			} else if ( api && 'function' === typeof api.reset ) {
				api.reset( id );
			}
		} catch ( e ) {
			// The vendor already forgot it; nothing left to clean up.
		}
		delete mount.dataset.widgetId;
	}

	/**
	 * Obtain one real challenge token for a provider.
	 *
	 * The descriptor says which call shape a provider speaks. "render" draws a
	 * widget into the mount (usually resolving without any interaction in
	 * managed mode). The key is the saved one from the panel's data-sitekey;
	 * edits are tested only after Save changes.
	 */
	function getToken( provider, siteKey, mount ) {
		var spec = VENDOR[ provider ];

		// A provider PHP supplied no descriptor for is not present in this
		// build, so there is nothing to load and nothing to test.
		if ( ! spec || ! spec.src || ! spec.global ) {
			return Promise.reject( new Error( 'provider' ) );
		}

		return loadScript( spec.src ).then( function () {
			return new Promise( function ( resolve, reject ) {
				var widget = vendorApi( provider );
				if ( ! widget || 'function' !== typeof widget.render ) {
					reject( new Error( 'script' ) );
					return;
				}

				// Tell the vendor to drop the previous instance before the node
				// goes away. Clearing the DOM alone leaves its internal registry
				// pointing at a element that no longer exists, which it warns
				// about and which leaks a registration per test.
				removeWidget( provider, mount );
				mount.innerHTML = '';

				mount.dataset.widgetId = widget.render( mount, {
					sitekey: siteKey,
					callback: resolve,
					// A bad site key, or a domain the provider does not know,
					// fails here rather than server-side — the only place a
					// wrong SITE key is ever detectable.
					'error-callback': function () {
						reject( new Error( 'sitekey' ) );
					},
					'expired-callback': function () {
						reject( new Error( 'expired' ) );
					},
				} );
			} );
		} );
	}

	ready( function () {
		var select = document.getElementById( 'vakanssi-antispam-provider' );

		/* ---------------------------------------------------------------
		 * Collapse the cards for providers that are not selected.
		 *
		 * Visibility ONLY. The inputs stay in the DOM because the settings
		 * sanitiser rebuilds from the POST — a card that stopped being
		 * submitted would lose its saved keys on the next save.
		 * ------------------------------------------------------------- */
		function cards() {
			return Array.prototype.slice.call(
				document.querySelectorAll( '[id^="card-antispam-"]' )
			);
		}

		function syncCards() {
			if ( ! select ) {
				return;
			}

			var all = cards();

			// "None" is the default on a fresh install, and no card belongs to
			// it. Collapsing everything that is not the selected provider would
			// then hide every key field, leaving the operator an empty section
			// and no way to set a challenge up at all. With nothing selected
			// there is no basis for a collapse, so show the lot.
			var chosen = all.some( function ( card ) {
				return card.id.replace( 'card-antispam-', '' ) === select.value;
			} );

			all.forEach( function ( card ) {
				var id = card.id.replace( 'card-antispam-', '' );
				var active = id === select.value;
				var hide = chosen && ! active;
				card.classList.toggle( 'is-active-provider', active );
				card.hidden = hide;
			} );
		}

		if ( select ) {
			select.addEventListener( 'change', syncCards );
			syncCards();
		}

		/* ---------------------------------------------------------------
		 * "Test these keys"
		 * ------------------------------------------------------------- */
		/**
		 * Send the token for verification and report back in place.
		 *
		 * Deliberately a fetch, not a form submit. Submitting reloaded the whole
		 * settings page just to show one line of text: the view jumped to an
		 * anchor, and any unsaved edits elsewhere on the tab were thrown away.
		 */
		function submitTest( panel, token ) {
			var body = new URLSearchParams( {
				action: 'vakanssi_antispam_test',
				_wpnonce: panel.dataset.nonce,
				provider: panel.dataset.provider,
				token: token,
			} );

			return fetch( panel.dataset.endpoint, {
				method: 'POST',
				body: body,
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			} )
				.then( function ( response ) {
					return response.json();
				} )
				.then( function ( payload ) {
					return payload && payload.data ? payload.data : null;
				} );
		}

		/**
		 * Paint a verification result onto its own card.
		 */
		function showResult( panel, result ) {
			var card = panel.closest( '[id^="card-antispam-"]' );
			var state = card.querySelector( '[data-vakanssi-antispam-state]' );
			var notice = card.querySelector( '[data-vakanssi-antispam-result]' );

			if ( state && result.status ) {
				state.textContent = result.status;
				state.className = 'vakanssi-antispam-state ' + ( result.status_class || '' );
			}

			notice.className =
				'notice inline vakanssi-antispam-result notice-' + ( result.ok ? 'success' : 'error' );
			notice.innerHTML = '';

			var headline = document.createElement( 'p' );
			headline.appendChild( document.createElement( 'strong' ) ).textContent = result.message || '';
			notice.appendChild( headline );

			if ( result.detail ) {
				var detail = document.createElement( 'p' );
				detail.className = 'description';
				detail.textContent = result.detail;
				notice.appendChild( detail );
			}

			notice.hidden = false;
		}

		/**
		 * The failure message for a test that ended in the browser.
		 *
		 * @param {Error} err Why getToken() or the round trip failed.
		 * @return {string} The message for the card.
		 */
		function clientFailure( err ) {
			if ( 'timeout' === err.message ) {
				return (
					strings.timedOut ||
					'The test timed out. If a checkbox or puzzle appeared, finish it within the time, then test again.'
				);
			}
			if ( 'sitekey' === err.message ) {
				return strings.badSiteKey || 'The provider rejected the site key, or this domain is not allowed for it.';
			}
			return strings.noToken || 'Could not load the challenge. Check the site key and your connection.';
		}

		// How long a test may wait for the challenge. A visible checkbox
		// waits for a click, so without a limit "Testing…" could stay forever.
		var testTimeout = strings.testTimeout || 90000;

		var panels = document.querySelectorAll( '.vakanssi-antispam-test' );

		Array.prototype.forEach.call( panels, function ( panel ) {
			var siteKey = panel.dataset.sitekey;
			var button = panel.querySelector( '[data-vakanssi-antispam-test]' );

			if ( ! button || ! siteKey || ! panel.dataset.nonce ) {
				return;
			}

			var mount = panel.querySelector( '.vakanssi-antispam-widget' );
			var provider = panel.dataset.provider;

			// Enabled only once JS is present — without it there is no way to
			// get a token, so a submit could only ever report a false failure.
			button.disabled = false;

			function reset() {
				button.disabled = false;
				button.textContent = strings.test || 'Test these keys';
			}

			button.addEventListener( 'click', function () {
				// Pin the width before the label changes. "Testing…" is shorter
				// than "Test these keys", so the button would shrink mid-click
				// and tug its neighbours; measuring the rendered button handles
				// any translation, which a CSS min-width guess cannot.
				button.style.minWidth = button.getBoundingClientRect().width + 'px';
				button.disabled = true;
				button.textContent = strings.testing || 'Testing…';
				mount.textContent = '';

				var timer = null;
				var limit = new Promise( function ( resolve, reject ) {
					timer = setTimeout( function () {
						reject( new Error( 'timeout' ) );
					}, testTimeout );
				} );

				Promise.race( [ getToken( provider, siteKey, mount ), limit ] )
					.then( function ( token ) {
						clearTimeout( timer );
						return submitTest( panel, token );
					} )
					.then( function ( result ) {
						reset();
						removeWidget( provider, mount );
						mount.textContent = '';
						if ( result ) {
							showResult( panel, result );
						}
					} )
					.catch( function ( err ) {
						clearTimeout( timer );
						reset();
						removeWidget( provider, mount );
						mount.textContent = '';
						var message = clientFailure( err || new Error( 'script' ) );
						// A site key the provider refuses makes the form
						// unusable, so it is recorded like any failed test:
						// the server is asked with no token, which it reports
						// as a rejected site key and stores, and the status
						// line it returns no longer says "Active". A test that
						// could not finish here for another reason (no
						// connection, a timeout) is not about the keys, so it
						// is only shown, with the status line saying it failed.
						var recorded =
							err && 'sitekey' === err.message
								? submitTest( panel, '' ).catch( function () {
										return null;
								  } )
								: Promise.resolve( null );
						return recorded.then( function ( result ) {
							showResult(
								panel,
								result || {
									ok: false,
									message: message,
									detail: '',
									status: ( strings.failedStatus || 'Last test failed: %s' ).replace( '%s', message ),
									status_class: 'is-bad',
								}
							);
						} );
					} );
			} );
		} );
	} );
} )();
