/**
 * The optional zip of CV files on the upload step of Tools, Import,
 * "From another ATS (CSV)".
 *
 * A zip of CVs can be gigabytes, more than one request may carry, so it goes
 * up before the CSV form is sent, in chunks cut with File.slice(), each to
 * the admin-ajax handler AtsImportPage::handle_zip_chunk(). The server only
 * appends a chunk at the exact end of what it has; any other offset is
 * answered with the size it holds, and the next chunk starts there. So an
 * upload resumes after a dropped connection or a reload: the page first asks
 * AtsImportPage::handle_zip_status() how much of this file (same name, size
 * and last change) it already has. A chunk that fails (no answer, a server
 * error, the import busy for a moment) is tried 3 more times, waiting longer
 * each time. Once the zip is whole and checked, its token goes into the form
 * and the form is sent with the CSV.
 *
 * Without this script the field stays hidden and its input has no name, so
 * the form never carries the zip.
 *
 * Settings arrive from PHP via wp_localize_script() as window.vakanssiAtsZip
 * (every value a string).
 */
( function () {
	'use strict';

	var settings = window.vakanssiAtsZip || {};
	var RETRIES = 3;
	var OFFSET_FIXES = 5;
	// The smallest chunk tried after a web server answers 413 (its own body
	// limit, such as nginx's default 1 MB, below PHP's).
	var MIN_CHUNK = 262144;
	// What request() answers for a chunk the web server refused as too large.
	var TOO_LARGE = { tooLarge: true };

	function number( value, fallback ) {
		var parsed = parseInt( value, 10 );
		return isNaN( parsed ) || parsed < 0 ? fallback : parsed;
	}

	var chunkBytes = number( settings.chunkBytes, 5242880 ) || 5242880;
	var maxBytes = number( settings.maxBytes, 0 );
	var retryDelay = number( settings.retryDelay, 1000 );

	function text( key ) {
		return String( settings[ key ] || '' );
	}

	/**
	 * What the browser says about its file, so the server can tell it apart
	 * from another one across requests.
	 *
	 * @param {File} file The zip.
	 * @return {string} Name, size and last change.
	 */
	function clientOf( file ) {
		return file.name + '|' + file.size + '|' + ( file.lastModified || 0 );
	}

	function wait( ms ) {
		return new Promise( function ( resolve ) {
			window.setTimeout( resolve, ms );
		} );
	}

	/**
	 * One POST to an admin-ajax action.
	 *
	 * @param {string}    action Action.
	 * @param {Object}    fields Fields.
	 * @param {Blob|null} chunk  Chunk to send, or null.
	 * @return {Promise<{status: number, json: Object|null}>} The answer.
	 */
	function post( action, fields, chunk ) {
		var body = new window.FormData();
		var url = String( settings.ajaxUrl || '' );
		body.append( '_wpnonce', String( settings.nonce || '' ) );
		Object.keys( fields ).forEach( function ( key ) {
			body.append( key, String( fields[ key ] ) );
		} );
		if ( chunk ) {
			body.append( 'vakanssi_ats_zip_chunk', chunk, 'chunk' );
		}
		// The action rides in the address: a body PHP drops still names it.
		url += ( -1 === url.indexOf( '?' ) ? '?' : '&' ) + 'action=' + encodeURIComponent( action );

		return window.fetch( url, { method: 'POST', body: body, credentials: 'same-origin' } ).then( function ( response ) {
			return response.json().then(
				function ( json ) {
					return { status: response.status, json: json };
				},
				function () {
					return { status: response.status, json: null };
				}
			);
		} );
	}

	/**
	 * Whether a failed request is worth trying again: no answer, an answer
	 * that is not ours, a server error, or the import busy for a moment.
	 *
	 * @param {{status: number, json: Object|null}} answer The answer.
	 * @return {boolean} Try again.
	 */
	function retryable( answer ) {
		// WordPress answers a nonce that failed with -1 and HTTP 403.
		if ( 403 === answer.status ) {
			return false;
		}
		if ( ! answer.json || 'object' !== typeof answer.json ) {
			return true;
		}
		if ( answer.json.success ) {
			return false;
		}
		var code = answer.json.data && answer.json.data.code;
		return 'zip_busy' === code || ( answer.status >= 500 && ! code );
	}

	/**
	 * A request, tried again up to 3 times (after 1, 2, then 4 times the
	 * retry delay) while it fails in a way that may pass.
	 *
	 * @param {string}    action Action.
	 * @param {Object}    fields Fields.
	 * @param {Blob|null} chunk  Chunk.
	 * @return {Promise<Object>} The JSON answer (TOO_LARGE for an HTTP 413), or a rejection with the message to show.
	 */
	function request( action, fields, chunk ) {
		function attempt( tries ) {
			return post( action, fields, chunk ).then(
				function ( answer ) {
					// The web server in front refused the body before PHP saw
					// it: trying the same size again cannot help.
					if ( 413 === answer.status ) {
						return TOO_LARGE;
					}
					if ( ! retryable( answer ) ) {
						if ( ! answer.json || 'object' !== typeof answer.json ) {
							throw new Error( text( 403 === answer.status ? 'session' : 'failed' ) );
						}
						return answer.json;
					}
					if ( tries >= RETRIES ) {
						var data = answer.json && answer.json.data;
						throw new Error( ( data && data.message ) || text( 'failed' ) );
					}
					return wait( retryDelay * Math.pow( 2, tries ) ).then( function () {
						return attempt( tries + 1 );
					} );
				},
				function () {
					if ( tries >= RETRIES ) {
						throw new Error( text( 'network' ) );
					}
					return wait( retryDelay * Math.pow( 2, tries ) ).then( function () {
						return attempt( tries + 1 );
					} );
				}
			);
		}

		return attempt( 0 );
	}

	function failure( json ) {
		return new Error( ( json && json.data && json.data.message ) || text( 'failed' ) );
	}

	/**
	 * Upload a zip, resuming where the server stands.
	 *
	 * @param {File}     file       The zip.
	 * @param {Function} onProgress Called with the whole percentage sent, and true while the last chunk goes (the server checks the zip before it answers that one).
	 * @return {Promise<{token: string}>} The token naming the finished zip.
	 */
	function upload( file, onProgress ) {
		var report = 'function' === typeof onProgress ? onProgress : function () {};
		if ( ! file || ! file.size ) {
			return Promise.reject( new Error( text( 'empty' ) ) );
		}
		if ( ! /\.zip$/i.test( String( file.name || '' ) ) ) {
			return Promise.reject( new Error( text( 'notZip' ) ) );
		}
		if ( maxBytes > 0 && file.size > maxBytes ) {
			return Promise.reject( new Error( text( 'tooBig' ) ) );
		}

		var total = file.size;
		var client = clientOf( file );
		var fixes = 0;
		var shown = -1;

		function progress( offset, checking ) {
			var percent = Math.floor( ( offset / total ) * 100 );
			if ( percent !== shown || checking ) {
				shown = percent;
				report( percent, !! checking );
			}
		}

		function send( offset ) {
			// A zip smaller than one chunk goes in about ten parts, so its
			// percentage moves too instead of jumping from 0 to checking.
			var size = total < chunkBytes ? Math.min( chunkBytes, Math.max( MIN_CHUNK, Math.ceil( total / 10 ) ) ) : chunkBytes;
			var end = Math.min( offset + size, total );
			progress( offset, end >= total );
			return request(
				settings.chunkAction,
				{ offset: offset, total: total, client: client },
				file.slice( offset, end )
			).then( function ( json ) {
				// Too large for the web server: the same offset again, in a
				// chunk half the size, down to MIN_CHUNK. Not a retry.
				if ( TOO_LARGE === json ) {
					if ( chunkBytes <= MIN_CHUNK ) {
						throw new Error( text( 'tooLarge' ) );
					}
					chunkBytes = Math.max( MIN_CHUNK, Math.floor( chunkBytes / 2 ) );
					return send( offset );
				}
				var data = ( json && json.data ) || {};
				if ( json && json.success ) {
					fixes = 0;
					if ( data.complete ) {
						progress( total, false );
						return { token: String( data.token || '' ) };
					}
					return send( number( data.received, 0 ) );
				}
				// Not where the server stands: go on from there.
				if ( 'offset' === data.code && fixes < OFFSET_FIXES ) {
					fixes++;
					return send( number( data.received, 0 ) );
				}
				throw failure( json );
			} );
		}

		return request( settings.statusAction, { total: total, client: client }, null ).then( function ( json ) {
			if ( ! json || TOO_LARGE === json || ! json.success ) {
				throw failure( TOO_LARGE === json ? null : json );
			}
			var data = json.data || {};
			chunkBytes = number( data.chunk_bytes, chunkBytes ) || chunkBytes;
			if ( data.complete ) {
				progress( total, false );
				return { token: String( data.token || '' ) };
			}
			// Every byte arrived before, but the request that would have
			// checked them died: one chunk of the last byte finishes it.
			if ( data.finishing ) {
				return send( total - 1 );
			}
			return send( Math.min( number( data.received, 0 ), total - 1 ) );
		} );
	}

	/**
	 * Wire the upload step's form.
	 *
	 * @return {void}
	 */
	function init() {
		var form = document.getElementById( 'vakanssi-ats-upload-form' );
		var field = document.getElementById( 'vakanssi-ats-zip-field' );
		var input = document.getElementById( 'vakanssi-ats-zip' );
		if ( ! form || ! field || ! input ) {
			return;
		}
		field.hidden = false;

		var token = document.getElementById( 'vakanssi-ats-zip-token' );
		var kept = document.getElementById( 'vakanssi-ats-zip-kept' );
		var status = document.getElementById( 'vakanssi-ats-zip-status' );
		var bar = document.getElementById( 'vakanssi-ats-zip-bar' );
		var meter = field.querySelector( '.vakanssi-ats-zip-progress' );
		var error = document.getElementById( 'vakanssi-ats-zip-error' );
		var sending = false;

		// A page left during the upload drops the connection; the upload
		// can be resumed, but the admin should be asked first.
		function warnBeforeLeaving( event ) {
			event.preventDefault();
			event.returnValue = '';
		}

		// The box that keeps a zip already uploaded is printed without a
		// name, so a browser without this script never keeps a zip the admin
		// could not see; it counts only now that the field is shown.
		if ( kept ) {
			kept.name = String( settings.tokenField || 'vakanssi_ats_zip' );
		}

		function buttons( disabled ) {
			Array.prototype.forEach.call( form.querySelectorAll( '[type="submit"]' ), function ( button ) {
				button.disabled = disabled;
			} );
		}

		function showError( message ) {
			if ( status ) {
				status.textContent = '';
			}
			if ( error ) {
				error.querySelector( 'p' ).textContent = message;
				error.hidden = false;
			}
		}

		function clearError() {
			if ( error ) {
				error.hidden = true;
			}
		}

		input.addEventListener( 'change', clearError );
		var csvInput = document.getElementById( 'vakanssi-ats-csv' );
		if ( csvInput ) {
			csvInput.addEventListener( 'change', clearError );
		}

		form.addEventListener( 'submit', function ( event ) {
			if ( sending ) {
				event.preventDefault();
				return;
			}
			var file = input.files && input.files[ 0 ];
			if ( ! file ) {
				return;
			}
			event.preventDefault();
			// The CSV is required: without it the form fails with "no file"
			// after the whole zip has gone up, which can be gigabytes.
			var csv = document.getElementById( 'vakanssi-ats-csv' );
			if ( csv && ! ( csv.files && csv.files[ 0 ] ) ) {
				showError( text( 'noCsv' ) );
				return;
			}
			// The CSV is locked while the zip uploads, so the file that goes
			// with the form is the one the admin chose before the click. It
			// is given back (a disabled control is left out of the form)
			// right before the form is sent.
			var chosen = csv && csv.files ? csv.files[ 0 ] : null;
			sending = true;
			window.addEventListener( 'beforeunload', warnBeforeLeaving );
			buttons( true );
			input.disabled = true;
			if ( csv ) {
				csv.disabled = true;
			}
			// The Upload button is disabled now, which would drop the focus
			// to the page: the status line, which reads out the progress,
			// takes it instead.
			if ( status ) {
				status.setAttribute( 'tabindex', '-1' );
				status.focus();
			}
			if ( error ) {
				error.hidden = true;
			}
			if ( meter ) {
				meter.hidden = false;
			}

			upload( file, function ( percent, checking ) {
				if ( bar ) {
					bar.value = percent;
				}
				if ( status ) {
					status.textContent = checking ? text( 'checking' ) : text( 'progress' ).replace( '%s', String( percent ) + '%' );
				}
			} ).then(
				function ( result ) {
					// The form is sent next, which leaves the page on purpose.
					window.removeEventListener( 'beforeunload', warnBeforeLeaving );
					if ( csv ) {
						csv.disabled = false;
					}
					// Re-checked: the form must not go without the CSV, or with a different one.
					if ( csv && ( ! csv.files || csv.files[ 0 ] !== chosen ) ) {
						sending = false;
						buttons( false );
						input.disabled = false;
						if ( meter ) {
							meter.hidden = true;
						}
						showError( text( 'csvChanged' ) );
						// The error says to choose the CSV again: put the cursor there.
						if ( csv && typeof csv.focus === 'function' ) {
							csv.focus();
						}
						return;
					}
					if ( token ) {
						token.name = String( settings.tokenField || 'vakanssi_ats_zip' );
						token.value = result.token;
					}
					// The new zip replaced the one the box named.
					if ( kept ) {
						kept.checked = false;
						kept.disabled = true;
					}
					if ( status ) {
						status.textContent = text( 'done' );
					}
					// Not form.submit(): submit_button() names its button
					// "submit", which hides the method on the form.
					window.HTMLFormElement.prototype.submit.call( form );
				},
				function ( problem ) {
					window.removeEventListener( 'beforeunload', warnBeforeLeaving );
					sending = false;
					buttons( false );
					input.disabled = false;
					if ( csv ) {
						csv.disabled = false;
					}
					if ( meter ) {
						meter.hidden = true;
					}
					showError( ( problem && problem.message ) || text( 'failed' ) );
					// Back to the button the admin pressed.
					var again = form.querySelector( '[type="submit"]' );
					if ( again ) {
						again.focus();
					}
				}
			);
		} );
	}

	window.vakanssiAtsZipUpload = { upload: upload, clientOf: clientOf, init: init };

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
