/**
 * REST reachability canary: if the vakanssi/v1 namespace can't be reached,
 * the boards on this screen are dead — say so instead of failing silently.
 */
( function () {
	'use strict';

	var cfg = window.vakanssiRestCanary;
	if ( ! cfg ) {
		return;
	}

	var OK_ERROR_CODES = [ 'rest_forbidden', 'vakanssi_forbidden' ];

	function showBanner() {
		if ( document.getElementById( 'vakanssi-rest-canary' ) ) {
			return;
		}
		var div = document.createElement( 'div' );
		div.id = 'vakanssi-rest-canary';
		div.className = 'notice notice-error';
		var p = document.createElement( 'p' );
		var strong = document.createElement( 'strong' );
		strong.textContent = cfg.title + ' ';
		var link = document.createElement( 'a' );
		link.href = cfg.docsUrl;
		link.target = '_blank';
		link.rel = 'noopener';
		link.textContent = cfg.linkText;
		p.appendChild( strong );
		p.appendChild( document.createTextNode( cfg.message + ' ' ) );
		p.appendChild( link );
		div.appendChild( p );
		var wrap = document.querySelector( '.wrap' ) || document.body;
		wrap.insertBefore( div, wrap.firstChild );
	}

	function probe() {
		window
			.fetch( cfg.healthUrl, {
				headers: { 'X-WP-Nonce': cfg.nonce },
				credentials: 'same-origin'
			} )
			.then( function ( res ) {
				var type = res.headers.get( 'content-type' ) || '';
				if ( type.indexOf( 'application/json' ) === -1 ) {
					showBanner();
					return null;
				}
				if ( res.ok ) {
					return null;
				}
				return res.json().then( function ( body ) {
					if ( ! body || OK_ERROR_CODES.indexOf( body.code ) === -1 ) {
						showBanner();
					}
				} );
			} )
			.catch( showBanner );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', probe );
	} else {
		probe();
	}
} )();
