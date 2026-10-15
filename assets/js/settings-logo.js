/**
 * Company-logo media picker on Settings → General (build-free, no jQuery).
 *
 * @package Vakanssi
 */
( function () {
	'use strict';

	function init() {
		var wrap = document.getElementById( 'vakanssi-logo-field' );
		if ( ! wrap || ! window.wp || ! window.wp.media ) {
			return;
		}

		var input   = document.getElementById( 'vakanssi-company-logo-id' );
		var preview = document.getElementById( 'vakanssi-logo-preview' );
		var choose  = document.getElementById( 'vakanssi-logo-choose' );
		var remove  = document.getElementById( 'vakanssi-logo-remove' );
		var frame   = null;

		choose.addEventListener( 'click', function ( e ) {
			e.preventDefault();
			if ( ! frame ) {
				frame = window.wp.media( {
					title: choose.getAttribute( 'data-title' ) || '',
					library: { type: [ 'image/png', 'image/jpeg', 'image/gif' ] },
					multiple: false
				} );
				frame.on( 'select', function () {
					var att = frame.state().get( 'selection' ).first().toJSON();
					// Prefer the uncropped 'medium' size (falls back to full) so the
					// preview shows the whole logo — the PHP-rendered inline style
					// scales it to fit; never the square-cropped 'thumbnail'.
					var url = att.sizes && att.sizes.medium ? att.sizes.medium.url : att.url;
					input.value = String( att.id );
					preview.src = url;
					preview.style.display = 'block';
					remove.style.display = '';
				} );
			}
			frame.open();
		} );

		remove.addEventListener( 'click', function ( e ) {
			e.preventDefault();
			input.value = '0';
			preview.src = '';
			preview.style.display = 'none';
			remove.style.display = 'none';
		} );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
