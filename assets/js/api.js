/**
 * Vakanssi — shared REST client (`window.vakanssi.api`).
 *
 * The ONE `vakanssi/v1` fetch wrapper every admin island depends on, instead
 * of each copy-pasting its own `api()`/`apiRaw()` pair (pipeline.js, notes.js
 * and interviews.js all did). Uses
 * WordPress's bundled `wp.apiFetch` package so it ships from source with no
 * webpack build.
 *
 * Every rejection is decorated (never swallowed) so callers can branch on a
 * normalized shape instead of re-parsing the raw REST error body themselves:
 *
 * - A 409 `vakanssi_conflict` (the optimistic-concurrency precondition the
 *   backend's compare-and-swap writes return — see PipelineService::move()
 *   and friends) gets `err.conflict = { current, changedBy, changedAt, bySelf }`,
 *   read straight off the error's `data.current` / `data.changed_by` /
 *   `data.changed_at` (see AbstractController::conflict_response()).
 *   `bySelf` is true when `changed_by` is this same user (from another
 *   tab, window or device); the server then sends a message that says so, and a
 *   caller that composes its own "X changed it" copy shows that instead.
 * - An expired/invalid REST nonce (`rest_cookie_invalid_nonce`, e.g. a tab
 *   left open across a session timeout) gets `err.sessionExpired = true`.
 *
 * @package Vakanssi
 */
( function ( wp, settings ) {
	'use strict';

	window.vakanssi = window.vakanssi || {};

	if ( ! wp || ! wp.apiFetch || ! settings ) {
		return;
	}

	var apiFetch = wp.apiFetch;

	/**
	 * Build the REST URL for a "route?query" caller path.
	 *
	 * With plain permalinks `settings.restRoot` is already
	 * "index.php?rest_route=/" — a query string on `path` (e.g.
	 * "applications?job=1&per_page=100", used by the pipeline board) would
	 * then produce a URL with a SECOND "?". apiFetch's user-locale
	 * middleware calls `addQueryArgs( url, { _locale: 'user' } )`, which
	 * splits at the FIRST "?" only, so that second "?" and everything after
	 * it gets re-encoded INTO the `rest_route` value
	 * ("...applications%3Fjob=1...") and the request 404s
	 * (`rest_no_route`). Splitting the caller's path ourselves and joining
	 * its query with "&" keeps `rest_route` intact on both permalink modes.
	 *
	 * @param {string} path Path under vakanssi/v1, e.g. "applications?job=1".
	 * @return {string} Absolute REST URL, safe for both permalink modes.
	 */
	function buildUrl( path ) {
		var at = path.indexOf( '?' );
		var route = at === -1 ? path : path.slice( 0, at );
		var query = at === -1 ? '' : path.slice( at + 1 );
		var url = settings.restRoot + 'vakanssi/v1/' + route;
		if ( query ) {
			url += ( url.indexOf( '?' ) === -1 ? '?' : '&' ) + query;
		}
		return url;
	}

	/**
	 * Decorate a rejected apiFetch error with `.conflict`/`.sessionExpired`
	 * when it matches one of those two known shapes, then always rethrow —
	 * this never swallows an error or changes the resolved/rejected outcome,
	 * only annotates it.
	 *
	 * @param {*} err Rejection value from wp.apiFetch — usually the parsed
	 *                REST error body, `{ code, message, data }`.
	 * @throws {*} Always rethrows `err`.
	 */
	function decorate( err ) {
		if ( err && 'vakanssi_conflict' === err.code ) {
			var changedBy = ( err.data && err.data.changed_by ) || null;
			var me = parseInt( settings.currentUser, 10 ) || 0;
			err.conflict = {
				current: ( err.data && err.data.current ) || null,
				changedBy: changedBy,
				changedAt: ( err.data && err.data.changed_at ) || '',
				bySelf: !! ( changedBy && me > 0 && parseInt( changedBy.id, 10 ) === me ),
			};
		}

		if ( err && 'rest_cookie_invalid_nonce' === err.code ) {
			err.sessionExpired = true;
		}

		throw err;
	}

	/**
	 * Call the plugin REST API with the shared nonce.
	 *
	 * @param {string} path   Path under vakanssi/v1, e.g. "applications?job=1".
	 * @param {Object} [opts] Fetch options (apiFetch-compatible).
	 * @return {Promise} Resolves with the parsed JSON body; rejects with the
	 *                   decorated error (see decorate()).
	 */
	function request( path, opts ) {
		opts = opts || {};
		opts.url = buildUrl( path );
		opts.headers = Object.assign( { 'X-WP-Nonce': settings.restNonce }, opts.headers || {} );
		return apiFetch( opts ).catch( decorate );
	}

	/**
	 * Same as request(), but resolves to the raw, unparsed `Response` object
	 * (headers intact) instead of the parsed JSON body — for callers that
	 * need response headers, e.g. list pagination reading X-WP-Total /
	 * X-WP-TotalPages. Note: with `parse: false`, apiFetch does not reject on
	 * a non-2xx HTTP status (it skips the parse-and-check-status step
	 * entirely), so decorate() only ever runs here on a genuine network
	 * failure — callers reading a raw Response are responsible for checking
	 * `response.ok`/`response.status` themselves.
	 *
	 * @param {string} path   Path under vakanssi/v1.
	 * @param {Object} [opts] Fetch options.
	 * @return {Promise} Resolves to the raw Response.
	 */
	function raw( path, opts ) {
		opts = opts || {};
		opts.parse = false;
		return request( path, opts );
	}

	window.vakanssi.api = {
		request: request,
		raw: raw,
	};
} )( window.wp, window.vakanssiApi );
