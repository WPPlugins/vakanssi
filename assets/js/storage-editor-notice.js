/**
 * Job editor: the storage notice, in the block editor's own notice area.
 *
 * The block editor hides notices printed on admin_notices, so the screen
 * where a site owner publishes the first job showed nothing about an
 * exposed CV folder. This shows the same message there. Before launch it is
 * a dismissible warning, hidden while the user's "Remind me later" holds;
 * once anything is at stake (the server said so when the screen loaded, or
 * this job is now published or scheduled) it is an error when the folder
 * answered a direct request, a warning otherwise, neither can be dismissed,
 * and the snooze no longer applies.
 *
 * Settings come from window.vakanssiStorageEditorNotice
 * (StorageNotice::enqueue_editor_notice()).
 */
( function () {
	'use strict';

	var ID = 'vakanssi-storage-notice';

	function start() {
		var settings = window.vakanssiStorageEditorNotice;
		var wp = window.wp;
		if ( ! settings || ! wp || ! wp.data || ! wp.data.dispatch ) {
			return;
		}
		var notices = wp.data.dispatch( 'core/notices' );
		if ( ! notices || ! notices.createNotice ) {
			return;
		}
		var messages = settings.messages || {};
		var serverLive = 0 === String( settings.state ).indexOf( 'live-' );
		var shown = '';

		function publishedHere() {
			var editor = wp.data.select( 'core/editor' );
			if ( ! editor || ! editor.getCurrentPostAttribute ) {
				return false;
			}
			var status = editor.getCurrentPostAttribute( 'status' );
			return 'publish' === status || 'future' === status;
		}

		function render() {
			var live = serverLive || publishedHere();
			var key;
			if ( ! live && settings.snoozed ) {
				// "Remind me later", before launch only.
				if ( 'snoozed' !== shown ) {
					shown = 'snoozed';
					if ( notices.removeNotice ) {
						notices.removeNotice( ID );
					}
				}
				return;
			}
			if ( live ) {
				key = settings.exposed ? 'liveExposed' : 'liveUnverified';
			} else {
				key = settings.exposed ? 'setupExposed' : 'setupUnverified';
			}
			if ( key === shown ) {
				return;
			}
			shown = key;
			if ( notices.removeNotice ) {
				notices.removeNotice( ID );
			}
			var actions = [];
			if ( settings.action && settings.action.url ) {
				actions.push( {
					label: settings.action.label,
					url: settings.action.url,
				} );
			}
			notices.createNotice(
				live && settings.exposed ? 'error' : 'warning',
				messages[ key ] || '',
				{
					id: ID,
					isDismissible: ! live,
					actions,
				}
			);
		}

		render();
		if ( wp.data.subscribe ) {
			wp.data.subscribe( render );
		}
	}

	if ( 'loading' !== document.readyState ) {
		start();
	} else {
		document.addEventListener( 'DOMContentLoaded', start );
	}
} )();
