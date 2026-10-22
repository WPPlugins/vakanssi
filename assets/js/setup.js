/**
 * Vakanssi setup wizard — optional enhancements.
 *
 * The wizard is fully functional without this file (plain form posts).
 * This only adds: blur-time email validation, the live "Resulting addresses"
 * on the careers step, create/existing panel toggling, import auto-continue,
 * and a double-submit guard.
 */
( function () {
	'use strict';

	/* Blur-time email validation (server re-validates regardless). */
	document.querySelectorAll( 'input[type="email"]' ).forEach( function ( input ) {
		input.addEventListener( 'blur', function () {
			var valid = input.value === '' || /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test( input.value );
			var note  = input.parentElement.querySelector( '.hp-js-error' );

			if ( valid ) {
				input.removeAttribute( 'aria-invalid' );
				if ( note ) {
					note.remove();
				}
				return;
			}

			input.setAttribute( 'aria-invalid', 'true' );
			if ( ! note ) {
				note = document.createElement( 'p' );
				note.className = 'hp-field-error hp-js-error';
				note.setAttribute( 'role', 'alert' );
				// The localized message is emitted by PHP as data-invalid-message
				// (OnboardingWizard::render_step_sender). The literal below is a
				// last-ditch fallback only — this file has no script
				// translations, so keep the translated copy on the PHP side.
				note.textContent = input.getAttribute( 'data-invalid-message' ) || 'Please enter a valid email address.';
				input.insertAdjacentElement( 'afterend', note );
			}
		} );
	} );

	/* Resulting addresses on the Careers step: re-render the two address pills
	   whenever the choice, the picked page, or the typed title changes. The
	   server renders the selected choice's addresses; this only keeps them in
	   step with the controls. Per-option `data-base` is the job base the server
	   computed for that page (same rules the save applies), so the guards are
	   not re-implemented here — except the plain-ASCII check for a typed title. */
	var addresses = document.querySelector( '[data-hp-addresses]' );
	var pageSelect = document.getElementById( 'hp_careers_page' );
	var titleInput = document.getElementById( 'hp_careers_title' );
	if ( addresses ) {
		var host        = addresses.getAttribute( 'data-host' ) || '';
		var homePath    = addresses.getAttribute( 'data-home-path' ) || '';
		var currentBase = addresses.getAttribute( 'data-base' ) || 'jobs';
		var plain       = addresses.getAttribute( 'data-plain' ) === '1';
		var adoptOk     = addresses.getAttribute( 'data-adopt' ) === '1';
		var placeholder = addresses.getAttribute( 'data-placeholder' ) || 'job-title';
		var pagePill    = addresses.querySelector( '[data-hp-address="page"]' );
		var jobPill     = addresses.querySelector( '[data-hp-address="job"]' );

		/* A close mirror of sanitize_title() for the preview: fold accents,
		   turn dashes and dots into hyphens, drop quotes and any other
		   punctuation, collapse whitespace. Anything still non-ASCII after
		   folding is what PHP would percent-encode. The server is the
		   authority on save; the receipt shows the truth. */
		var fold = function ( text ) {
			return String( text ).normalize( 'NFKD' ).replace( /[\u0300-\u036f]/g, '' );
		};
		var slugify = function ( text ) {
			return fold( text ).toLowerCase()
				.replace( /[\u2013\u2014\u00a0 .]/g, '-' )
				.replace( /[\u2018\u2019\u201c\u201d\u00ab\u00bb'"]/g, '' )
				.replace( /[^a-z0-9 _-]/g, '' )
				.replace( /\s+/g, '-' ).replace( /-+/g, '-' ).replace( /^-+|-+$/g, '' );
		};
		var relative = function ( url ) {
			var m    = String( url ).match( /^[a-z]+:\/\/[^\/]+(\/[^?#]*)?(\?[^#]*)?/ );
			var path = m && m[ 1 ] ? m[ 1 ] : '/';
			if ( homePath && path.indexOf( homePath + '/' ) === 0 ) {
				path = path.slice( homePath.length );
			}
			return path + ( m && m[ 2 ] ? m[ 2 ] : '' );
		};
		var pill = function ( el, path, ph ) {
			if ( ! el ) {
				return;
			}
			el.textContent = '';
			var d = document.createElement( 'span' );
			d.className   = 'hp-url-domain';
			d.textContent = host;
			var p = document.createElement( 'span' );
			p.className = 'hp-url-path';
			if ( ph && path.indexOf( ph ) !== -1 ) {
				var parts = path.split( ph );
				p.appendChild( document.createTextNode( parts[ 0 ] ) );
				var i = document.createElement( 'i' );
				i.textContent = ph;
				p.appendChild( i );
				p.appendChild( document.createTextNode( parts.slice( 1 ).join( ph ) ) );
			} else {
				p.textContent = path;
			}
			el.appendChild( d );
			el.appendChild( p );
		};
		var render = function () {
			var checked = document.querySelector( 'input[name="careers_mode"]:checked' );
			var mode    = checked ? checked.value : 'create';
			var base    = currentBase;
			var pagePath;
			var fixedPage = addresses.getAttribute( 'data-' + mode + '-page' );
			if ( fixedPage ) {
				// Restore, or create while a page is already stored: the server
				// precomputed these because the controls cannot tell.
				pagePath = fixedPage;
				base     = addresses.getAttribute( 'data-' + mode + '-base' ) || currentBase;
			} else if ( mode === 'existing' && pageSelect && pageSelect.selectedIndex >= 0 ) {
				var option = pageSelect.options[ pageSelect.selectedIndex ];
				pagePath   = relative( option.getAttribute( 'data-url' ) || '' );
				base       = option.getAttribute( 'data-base' ) || currentBase;
			} else if ( mode === 'create' ) {
				var raw    = titleInput && titleInput.value ? titleInput.value.trim() : '';
				var folded = fold( raw );
				var ascii  = ! /[^\x00-\x7F]/.test( folded );
				var slug;
				if ( raw === '' ) {
					slug = 'careers';
				} else if ( ascii ) {
					slug = slugify( raw ) || 'careers';
				} else {
					// sanitize_title() percent-encodes anything non-ASCII: the page
					// keeps that address, but it can never become a rewrite base.
					slug = encodeURIComponent( folded.toLowerCase().replace( /\s+/g, '-' ) );
				}
				pagePath = plain ? '/?pagename=' + slug : '/' + slug + '/';
				// Only an ASCII slug can become a rewrite base; the server has
				// already said whether adopting any slug is allowed right now.
				if ( adoptOk && ascii && /^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/.test( slug ) && slug !== currentBase ) {
					base = slug;
				}
			} else {
				return;
			}
			pill( pagePill, pagePath, '' );
			pill( jobPill, plain ? '/?vakanssi_job=' + placeholder : '/' + base + '/' + placeholder + '/', placeholder );
		};
		if ( pageSelect ) {
			pageSelect.addEventListener( 'change', render );
		}
		if ( titleInput ) {
			titleInput.addEventListener( 'input', render );
		}
		document.querySelectorAll( 'input[name="careers_mode"]' ).forEach( function ( radio ) {
			radio.addEventListener( 'change', render );
		} );
	}


	/* Brand colour: presets, the native picker and the hex field are one control.
	   No preview to paint; the only live feedback is the darkening note, which
	   uses the same stepping as Branding::palette() (toward black in 2% steps
	   until the colour clears 4.5:1 on white). */
	var brandField = document.querySelector( '[data-hp-brand-field]' );
	if ( brandField ) {
		var swatchRadios = Array.prototype.slice.call( brandField.querySelectorAll( 'input[name="brand_color"]' ) );
		var hexInput     = brandField.querySelector( '.hp-swatch-hex' );
		var pickerInput  = brandField.querySelector( '.hp-swatch-picker' );
		var darkenNote   = brandField.querySelector( '[data-hp-darken-note]' );
		var darkenTpl    = darkenNote ? darkenNote.getAttribute( 'data-template' ) || '' : '';

		var normalizeHex = function ( raw ) {
			var h = String( raw || '' ).trim().toLowerCase();
			if ( h && h.charAt( 0 ) !== '#' ) {
				h = '#' + h;
			}
			if ( /^#[0-9a-f]{3}$/.test( h ) ) {
				h = '#' + h[ 1 ] + h[ 1 ] + h[ 2 ] + h[ 2 ] + h[ 3 ] + h[ 3 ];
			}
			return /^#[0-9a-f]{6}$/.test( h ) ? h : null;
		};
		var toRgb = function ( hex ) {
			return [ parseInt( hex.slice( 1, 3 ), 16 ), parseInt( hex.slice( 3, 5 ), 16 ), parseInt( hex.slice( 5, 7 ), 16 ) ];
		};
		var luminance = function ( hex ) {
			var c = toRgb( hex ).map( function ( v ) {
				v = v / 255;
				return v <= 0.03928 ? v / 12.92 : Math.pow( ( v + 0.055 ) / 1.055, 2.4 );
			} );
			return 0.2126 * c[ 0 ] + 0.7152 * c[ 1 ] + 0.0722 * c[ 2 ];
		};
		var contrastOnWhite = function ( hex ) {
			return ( 1 + 0.05 ) / ( luminance( hex ) + 0.05 );
		};
		var mix = function ( hex, target, weight ) {
			var a = toRgb( hex ), b = toRgb( target ), out = '#';
			for ( var i = 0; i < 3; i++ ) {
				var v = Math.round( a[ i ] * weight + b[ i ] * ( 1 - weight ) );
				out += ( '0' + Math.max( 0, Math.min( 255, v ) ).toString( 16 ) ).slice( -2 );
			}
			return out;
		};
		var legible = function ( hex ) {
			for ( var w = 100; w >= 0; w -= 2 ) {
				var shade = mix( hex, '#000000', w / 100 );
				if ( contrastOnWhite( shade ) >= 4.5 ) {
					return shade;
				}
			}
			return '#000000';
		};
		var note = function ( hex ) {
			if ( ! darkenNote ) {
				return;
			}
			var used = legible( hex );
			darkenNote.hidden = used === hex;
			darkenNote.textContent = used === hex ? '' : darkenTpl.replace( '%s', used );
		};

		swatchRadios.forEach( function ( radio ) {
			radio.addEventListener( 'change', function () {
				if ( ! radio.checked ) {
					return;
				}
				if ( hexInput ) {
					hexInput.value = '';
					hexInput.placeholder = radio.value;
				}
				if ( pickerInput ) {
					pickerInput.value = radio.value;
				}
				note( radio.value );
			} );
		} );
		var custom = function ( raw, source, quiet ) {
			var hex = normalizeHex( raw );
			if ( ! hex ) {
				return;
			}
			var isPreset = swatchRadios.some( function ( r ) {
				return r.value === hex;
			} );
			swatchRadios.forEach( function ( radio ) {
				radio.checked = radio.value === hex;
			} );
			// Never write back into the control the person is using: rewriting
			// the hex field would expand "#abc" under their cursor, and setting a
			// colour input's value while its native popover is open makes Chrome
			// drop the drag. The source already holds the value; only the OTHER
			// control is synced. A preset typed by hand is cleared on change.
			if ( hexInput && source !== hexInput ) {
				hexInput.value = isPreset ? '' : hex;
			}
			if ( pickerInput && source !== pickerInput ) {
				pickerInput.value = hex;
			}
			// While the native picker is being dragged, only paint-level things
			// may change (the hex text, a swatch ring). Showing or hiding the
			// note reflows the page under Chromium's open popover, which is
			// enough to break the drag; the note catches up on commit.
			if ( ! quiet ) {
				note( hex );
			}
		};
		if ( pickerInput ) {
			pickerInput.addEventListener( 'input', function () {
				custom( pickerInput.value, pickerInput, true );
			} );
			pickerInput.addEventListener( 'change', function () {
				custom( pickerInput.value, pickerInput );
			} );
		}
		if ( hexInput ) {
			hexInput.addEventListener( 'input', function () {
				custom( hexInput.value, hexInput );
			} );
			hexInput.addEventListener( 'change', function () {
				var hex = normalizeHex( hexInput.value );
				if ( hex ) {
					hexInput.value = swatchRadios.some( function ( r ) { return r.value === hex; } ) ? '' : hex;
				}
			} );
		}
	}

	/* From-address on another domain than the site: say so as they type. */
	var fromEmail  = document.getElementById( 'hp_from_email' );
	var domainHint = document.querySelector( '[data-hp-domain-hint]' );
	if ( fromEmail && domainHint ) {
		var siteHost = ( fromEmail.getAttribute( 'data-site-host' ) || '' ).toLowerCase();
		var template = domainHint.getAttribute( 'data-template' ) || '';
		var checkDomain = function () {
			var at       = fromEmail.value.lastIndexOf( '@' );
			var fromHost = at === -1 ? '' : fromEmail.value.slice( at + 1 ).toLowerCase().replace( /^www\./, '' ).trim();
			var related  = fromHost === siteHost
				|| fromHost.slice( -( siteHost.length + 1 ) ) === '.' + siteHost
				|| siteHost.slice( -( fromHost.length + 1 ) ) === '.' + fromHost;
			var show     = fromHost !== '' && siteHost !== '' && ! related;
			domainHint.hidden = ! show;
			if ( show ) {
				domainHint.textContent = template.replace( /%1\$s/g, fromHost ).replace( /%2\$s/g, siteHost );
			}
		};
		fromEmail.addEventListener( 'blur', checkDomain );
		fromEmail.addEventListener( 'input', checkDomain );
	}

	/* Page-picker filter: type to narrow the options on page-heavy sites.
	   The input ships hidden so no dead control appears without JS. */
	var pickerFilter = document.getElementById( 'hp_careers_filter' );
	if ( pickerFilter && pageSelect ) {
		pickerFilter.hidden = false;
		pickerFilter.addEventListener( 'input', function () {
			var term    = pickerFilter.value.toLowerCase();
			var options = Array.prototype.slice.call( pageSelect.options );

			options.forEach( function ( option ) {
				option.hidden = term !== '' && option.textContent.toLowerCase().indexOf( term ) === -1;
			} );

			var selected = pageSelect.options[ pageSelect.selectedIndex ];
			if ( selected && selected.hidden ) {
				var visible = options.filter( function ( option ) {
					return ! option.hidden;
				} );
				if ( visible.length ) {
					pageSelect.value = visible[ 0 ].value;
					pageSelect.dispatchEvent( new Event( 'change' ) );
				}
			}
		} );
	}

	/* The whole choice card selects its radio (the card is a div now, so the
	   radio's accessible name is its title, not the entire card). Clicks on
	   the controls inside the card are left alone. */
	document.querySelectorAll( '.hp-choice' ).forEach( function ( card ) {
		card.addEventListener( 'click', function ( event ) {
			if ( event.target.closest( 'input, select, label, a, button' ) ) {
				return;
			}
			var radio = card.querySelector( 'input[type="radio"]' );
			if ( radio && ! radio.checked && ! radio.disabled ) {
				radio.checked = true;
				radio.focus( { preventScroll: true } );
				radio.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			}
		} );
	} );

	/* "Connect “Jobs”" names the picked page; the Recommended badge belongs to
	   the page the scan recommended, so it hides when another page is picked. */
	var connectTitle = document.querySelector( '[data-hp-connect-title]' );
	var connectPick  = document.getElementById( 'hp_careers_page' );
	if ( connectTitle && connectPick && connectTitle.getAttribute( 'data-recommended' ) ) {
		var recommendedId = connectTitle.getAttribute( 'data-recommended' );
		var titleTemplate = connectTitle.getAttribute( 'data-template' ) || 'Connect “%s”';
		var badge         = document.querySelector( '[data-hp-recommended-badge]' );
		connectPick.addEventListener( 'change', function () {
			var option = connectPick.options[ connectPick.selectedIndex ];
			var name   = option ? option.textContent.replace( /\s*\([^)]*\)\s*$/, '' ) : '';
			connectTitle.textContent = titleTemplate.replace( '%s', name );
			if ( badge ) {
				badge.hidden = connectPick.value !== recommendedId;
			}
		} );
	}

	/* Show only the extra fields of the selected careers mode. */
	var modeInputs = document.querySelectorAll( 'input[name="careers_mode"]' );
	if ( modeInputs.length ) {
		var syncChoices = function () {
			modeInputs.forEach( function ( radio ) {
				var extra = radio.closest( '.hp-choice' ).querySelector( '.hp-choice-extra' );
				if ( extra ) {
					extra.style.display = radio.checked ? '' : 'none';
				}
			} );
		};
		modeInputs.forEach( function ( radio ) {
			radio.addEventListener( 'change', syncChoices );
		} );
		syncChoices();
	}

	/* Import batches: keep the loop moving while a run is in flight. Without
	   JS each batch is a "Continue import" click — progress is never lost. */
	var autoPanel = document.querySelector( '[data-hp-autocontinue]' );
	if ( autoPanel ) {
		var autoKey        = autoPanel.getAttribute( 'data-hp-autocontinue' );
		var continueButton = document.querySelector( 'button[name="run_import"][value="' + autoKey + '"]' );
		if ( continueButton ) {
			window.setTimeout( function () {
				continueButton.click();
			}, 600 );
		}
	}

	/*
	 * Double-submit guard: disable the primary button once submitted. The
	 * Finish screen's "Add to menu" form has only a secondary button; a
	 * double click there would race two inserts (the server keeps one).
	 */
	document.querySelectorAll( 'form' ).forEach( function ( form ) {
		form.addEventListener( 'submit', function () {
			var button = form.querySelector( '.hp-btn-primary' ) ||
				( form.classList.contains( 'hp-reach-form' ) ? form.querySelector( 'button[type="submit"]' ) : null );
			if ( button ) {
				window.setTimeout( function () {
					button.disabled = true;
				}, 0 );
			}
		} );
	} );
}() );
