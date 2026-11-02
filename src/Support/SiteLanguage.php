<?php
/**
 * This plugin's strings in the site's language, without switching locale.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Looks strings up in another locale's catalogue while the request stays in
 * its own language.
 *
 * A switch_to_locale() would do it too, but it reloads every text domain and
 * fires `change_locale`, which re-registers core's post types. In 1.3.3 that
 * ran on every Candidates screen load (InterviewSettings), so the lookup goes
 * straight to the catalogue instead.
 */
final class SiteLanguage {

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
	 * @param array<int|string, string> $msgids Source strings. Keys are kept.
	 * @param string                    $locale Locale to translate into.
	 * @return array<int|string, string>
	 */
	public static function translate( array $msgids, $locale ) {
		$controller = \WP_Translation_Controller::get_instance();
		self::load_catalogue( $controller, (string) $locale );

		$out = array();
		foreach ( $msgids as $key => $msgid ) {
			$found       = $controller->translate( (string) $msgid, '', 'vakanssi', (string) $locale );
			$out[ $key ] = false === $found ? (string) $msgid : (string) $found;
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
	private static function load_catalogue( \WP_Translation_Controller $controller, $locale ) {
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
}
