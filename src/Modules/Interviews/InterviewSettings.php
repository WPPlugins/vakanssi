<?php
/**
 * Interview settings value object.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Interviews;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Normalises the Interviews module's options (default duration, mode, and the
 * interview-type presets shown in the drawer). The `normalize()` half is
 * WordPress-free so it is unit-testable; `current()`/`defaults()` read WP options.
 *
 * The option key stays `vakanssi_scheduling` so settings saved before the
 * module was renamed survive the rename.
 */
final class InterviewSettings {

	const OPTION = 'vakanssi_scheduling';

	/**
	 * Allowed interview modes.
	 */
	const MODES = array( 'video', 'phone', 'onsite' );

	/**
	 * Shortest and longest interview, in minutes, anywhere one is set.
	 */
	const MIN_DURATION = 5;
	const MAX_DURATION = 480;

	/**
	 * Default length (minutes) and mode until the settings are saved.
	 */
	const DEFAULT_DURATION = 45;
	const DEFAULT_MODE     = 'video';

	/**
	 * An interview length in minutes, clamped to MIN_DURATION..MAX_DURATION.
	 *
	 * Used for the settings default. A length requested for one interview is
	 * refused above MAX_DURATION instead (see duration_error()) and raised to
	 * MIN_DURATION below it, as before.
	 *
	 * @param mixed $minutes Raw length.
	 * @return int
	 */
	public static function clamp_duration( $minutes ) {
		return max( self::MIN_DURATION, min( self::MAX_DURATION, (int) $minutes ) );
	}

	/**
	 * The length a create request asked for, or the site default when it did
	 * not ask.
	 *
	 * The REST create routes ran a missing `duration` through absint(), and
	 * the 0 that gives was raised to MIN_DURATION, so an interview created
	 * without a length lasted 5 minutes instead of the default set under
	 * Settings. Absent (null) or an empty string means "not asked"; anything
	 * else is the caller's number, refused or raised later as before.
	 *
	 * @param mixed $requested Raw `duration` request param.
	 * @return int
	 */
	public static function requested_duration( $requested ) {
		if ( null === $requested || ( is_string( $requested ) && '' === trim( $requested ) ) ) {
			return (int) self::current()['duration'];
		}

		return absint( $requested );
	}

	/**
	 * The refusal for a requested interview length above MAX_DURATION, or null.
	 *
	 * A length someone typed is refused rather than shortened without a word:
	 * the invite would otherwise carry a time they did not choose.
	 *
	 * @param mixed $minutes Requested length.
	 * @return \WP_Error|null
	 */
	public static function duration_error( $minutes ) {
		if ( (int) $minutes <= self::MAX_DURATION ) {
			return null;
		}

		return new \WP_Error(
			'vakanssi_invalid_duration',
			sprintf(
				/* translators: %d: longest interview, in minutes. */
				__( 'An interview can last at most %d minutes.', 'vakanssi' ),
				self::MAX_DURATION
			),
			array( 'status' => 400 )
		);
	}

	/**
	 * Normalise an interview mode to one of {@see MODES}, falling back to video.
	 *
	 * The single place that answers "is this a real mode". The list used to be
	 * spelled out three more times, hardcoded in places that never consulted
	 * this constant, so adding a fourth mode meant finding all three and a
	 * value normalised on one write path could have been rejected on another.
	 *
	 * @param mixed $mode Raw mode value (untrusted).
	 * @return string One of MODES.
	 */
	public static function clean_mode( $mode ) {
		$mode = strtolower( (string) $mode );

		return in_array( $mode, self::MODES, true ) ? $mode : self::MODES[0];
	}

	/**
	 * The name of an interview mode as the candidate reads it (the same
	 * words the candidate sees elsewhere). An unknown value reads as a
	 * video call, the default mode.
	 *
	 * @param string $mode Raw mode value (video|phone|onsite).
	 * @return string
	 */
	public static function mode_label( $mode ) {
		$labels = array(
			'video'  => __( 'Video call', 'vakanssi' ),
			'phone'  => __( 'Phone', 'vakanssi' ),
			'onsite' => __( 'Onsite', 'vakanssi' ),
		);

		return isset( $labels[ $mode ] ) ? $labels[ $mode ] : $labels['video'];
	}

	/**
	 * Default settings.
	 *
	 * @return array{duration:int, mode:string, types:array<int,string>}
	 */
	public static function defaults() {
		return array(
			'duration' => self::DEFAULT_DURATION,
			'mode'     => self::DEFAULT_MODE,
			'types'    => self::default_types(),
		);
	}

	/**
	 * The interview types a site starts with, in the SITE's language.
	 *
	 * Site data, like the default stage names: the drawer preselects the
	 * first one, it is stored as the interview's title and mailed to the
	 * candidate. Translated in the request's language, a recruiter whose
	 * profile is Hebrew stored and sent Hebrew titles on an English site. A
	 * saved list is used as saved and never passes through here.
	 *
	 * Read on every Candidates screen and Interviews settings screen while
	 * the list is unsaved, so the site's language is looked up without
	 * switching to it: switch_to_locale() reloads every text domain and
	 * fires `change_locale`, which re-registers core's post types.
	 *
	 * @return array<int, string>
	 */
	public static function default_types() {
		$site = get_locale();
		if ( determine_locale() !== $site ) {
			return self::in_site_language( array( 'Phone screen', 'Technical interview', 'Hiring manager', 'Onsite', 'Final round' ), $site );
		}

		// The same five, in the order above.
		return array(
			__( 'Phone screen', 'vakanssi' ),
			__( 'Technical interview', 'vakanssi' ),
			__( 'Hiring manager', 'vakanssi' ),
			__( 'Onsite', 'vakanssi' ),
			__( 'Final round', 'vakanssi' ),
		);
	}

	/**
	 * This plugin's strings in $locale's catalogue, without switching the
	 * request's locale. A string the catalogue lacks stays as written.
	 *
	 * The catalogue is loaded the way WordPress loads a domain just in time
	 * (the registry's folder for that locale, through load_textdomain(), so
	 * its filters and this plugin's own bundled-first order apply) and read
	 * from core's translation controller for that locale. Unlike __(), the
	 * `gettext` filters are not run on the result.
	 *
	 * @param array<int, string> $msgids Source strings, each also passed to __() in default_types().
	 * @param string             $locale Locale to translate into.
	 * @return array<int, string>
	 */
	private static function in_site_language( array $msgids, $locale ) {
		$controller = \WP_Translation_Controller::get_instance();
		self::load_site_catalogue( $controller, $locale );

		$out = array();
		foreach ( $msgids as $msgid ) {
			$found = $controller->translate( $msgid, '', 'vakanssi', $locale );
			$out[] = false === $found ? $msgid : (string) $found;
		}

		return $out;
	}

	/**
	 * Load this plugin's catalogue for $locale next to the request's own,
	 * leaving the request's locale current.
	 *
	 * @param \WP_Translation_Controller $controller Core's translation controller.
	 * @param string                     $locale     Locale to load.
	 * @return void
	 */
	private static function load_site_catalogue( \WP_Translation_Controller $controller, $locale ) {
		global $wp_textdomain_registry, $l10n_unloaded;

		if ( $controller->is_textdomain_loaded( 'vakanssi', $locale ) || isset( $l10n_unloaded['vakanssi'] ) ) {
			return;
		}
		if ( ! $wp_textdomain_registry instanceof \WP_Textdomain_Registry ) {
			return;
		}

		// The request's own catalogue first: load_textdomain() replaces the
		// domain's entry in $l10n, and an entry that is already there stops
		// the request's language from ever loading just in time.
		get_translations_for_domain( 'vakanssi' );

		$path = $wp_textdomain_registry->get( 'vakanssi', $locale );
		if ( ! $path ) {
			return;
		}

		$current = $controller->get_locale();
		load_textdomain( 'vakanssi', $path . 'vakanssi-' . $locale . '.mo', $locale );
		$controller->set_locale( $current );
	}

	/**
	 * The active settings (stored option merged over defaults).
	 *
	 * @return array{duration:int, mode:string, types:array<int,string>}
	 */
	public static function current() {
		$stored = get_option( self::OPTION, array() );

		return self::normalize( is_array( $stored ) ? $stored : array() );
	}

	/**
	 * Normalise raw settings into the canonical shape.
	 *
	 * @param array<string, mixed> $input Raw settings.
	 * @return array{duration:int, mode:string, types:array<int,string>}
	 */
	public static function normalize( array $input ) {
		// The types only when the stored list has none: building them can
		// switch the locale.
		$defaults = array(
			'duration' => self::DEFAULT_DURATION,
			'mode'     => self::DEFAULT_MODE,
		);

		$duration = isset( $input['duration'] ) ? (int) $input['duration'] : $defaults['duration'];
		$duration = self::clamp_duration( $duration );

		$mode = isset( $input['mode'] ) && in_array( $input['mode'], self::MODES, true ) ? (string) $input['mode'] : $defaults['mode'];

		$types = array();
		if ( isset( $input['types'] ) && is_array( $input['types'] ) ) {
			foreach ( $input['types'] as $type ) {
				$type = trim( (string) $type );
				if ( '' !== $type ) {
					$types[] = $type;
				}
			}
		}
		if ( empty( $types ) ) {
			$types = self::default_types();
		}

		return array(
			'duration' => $duration,
			'mode'     => $mode,
			'types'    => array_values( array_slice( $types, 0, 20 ) ),
		);
	}
}
