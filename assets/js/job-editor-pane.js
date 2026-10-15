/**
 * Block editor only: open the "Meta Boxes" pane by default on job screens.
 *
 * WordPress 7.0 changed the pane that hosts classic meta boxes under the
 * block canvas: it now hides its contents whenever the `metaBoxesMainIsOpen`
 * preference is not true, and core sets no default, so every user who has
 * never clicked the "Meta Boxes" bar sees it collapsed (6.7 only collapsed it
 * on short viewports). The Job details box lives there and carries the
 * fields Google-for-Jobs needs (location, employment type, salary), so a
 * first-time recruiter must not have to discover a bar at the bottom of the
 * screen to find them.
 *
 * `setDefaults` only fills the gap when the user has no saved choice: a user
 * who collapses the pane later still gets that persisted and respected. It is
 * never `set` (which would persist and override), and it is scoped by the PHP
 * enqueue to job post.php/post-new.php screens, so other post types keep
 * core's behaviour.
 */
( function ( wp ) {
	'use strict';

	if ( ! wp || ! wp.data || typeof wp.data.dispatch !== 'function' ) {
		return;
	}

	var preferences = wp.data.dispatch( 'core/preferences' );
	if ( ! preferences || typeof preferences.setDefaults !== 'function' ) {
		return;
	}

	var defaults = { metaBoxesMainIsOpen: true };

	// Core's first open uses "auto" height, i.e. the box's full content height,
	// which shrinks the title/description canvas to nothing (its flex-basis is
	// 0). Default to half the viewport so both are on screen, as 6.7's
	// half-height first open did; dragging the handle persists the user's own
	// height and wins from then on. Skipped on short viewports (core switches
	// to a toggle-only pane below 550px anyway) and in headless contexts.
	var height = Math.round( ( window.innerHeight || 0 ) * 0.5 );
	if ( height >= 200 ) {
		defaults.metaBoxesMainOpenHeight = height;
	}

	preferences.setDefaults( 'core/edit-post', defaults );
} )( window.wp );
