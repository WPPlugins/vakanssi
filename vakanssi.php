<?php
/**
 * Plugin Name:       Vakanssi: Careers Page, Hiring & Applicant Tracking
 * Plugin URI:        https://vakanssi.com/
 * Description:       All-in-one Hiring & ATS for WordPress: job listings, a careers page with Google-for-Jobs schema, applicant tracking with a drag-and-drop pipeline, confirmation and notification emails, and privacy tools.
 * Version:           1.3.19
 * Requires at least: 6.6
 * Requires PHP:      7.4
 * Author:            Vakanssi
 * Author URI:        https://savvy.co.il/en/
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       vakanssi
 * Domain Path:       /languages
 *
 * @package Vakanssi
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// A second copy of the plugin (a renamed folder) is already loaded: stop here
// rather than declare the same constants and functions twice.
if ( defined( 'VAKANSSI_VERSION' ) ) {
	return;
}

/*
 * ---------------------------------------------------------------------------
 * Core constants.
 * ---------------------------------------------------------------------------
 */
define( 'VAKANSSI_VERSION', '1.3.19' );
define( 'VAKANSSI_PLUGIN_FILE', __FILE__ );
define( 'VAKANSSI_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
define( 'VAKANSSI_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'VAKANSSI_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'VAKANSSI_SRC_DIR', VAKANSSI_PLUGIN_DIR . 'src/' );

// Minimum environment the foundation supports.
define( 'VAKANSSI_MIN_PHP', '7.4' );
define( 'VAKANSSI_MIN_WP', '6.6' );

/*
 * ---------------------------------------------------------------------------
 * PSR-4 autoloader.
 *
 * Maps the `Vakanssi\` namespace to the `src/` directory so the plugin runs
 * without a Composer build step. Composer is used for DEV tooling only
 * (phpcs/phpunit); no runtime Composer dependencies ship with the plugin.
 * ---------------------------------------------------------------------------
 */
require_once VAKANSSI_SRC_DIR . 'Support/Autoloader.php';
( new \Vakanssi\Support\Autoloader( 'Vakanssi\\', VAKANSSI_SRC_DIR ) )->register();

// Procedural helper functions (prefixed `vakanssi_`).
require_once VAKANSSI_SRC_DIR . 'Support/helpers.php';

/*
 * ---------------------------------------------------------------------------
 * Environment guard.
 *
 * If the host fails the minimum PHP/WP requirements, refuse to boot and show
 * an admin notice instead of fataling. Activation is also blocked (below).
 * ---------------------------------------------------------------------------
 */
if ( ! vakanssi_environment_supported() ) {
	add_action( 'admin_notices', 'vakanssi_environment_notice' );
	return;
}

/*
 * ---------------------------------------------------------------------------
 * Lifecycle hooks.
 *
 * Activation/deactivation run the installer/uninstaller. The heavy lifting
 * lives in dedicated classes so this file stays a thin bootstrap.
 * ---------------------------------------------------------------------------
 */
register_activation_hook(
	__FILE__,
	static function () {
		// Hard-stop activation on unsupported environments.
		if ( ! vakanssi_environment_supported() ) {
			deactivate_plugins( VAKANSSI_PLUGIN_BASENAME );
			wp_die(
				esc_html(
					sprintf(
						/* translators: 1: required PHP version, 2: required WordPress version. */
						__( 'Vakanssi requires PHP %1$s+ and WordPress %2$s+.', 'vakanssi' ),
						VAKANSSI_MIN_PHP,
						VAKANSSI_MIN_WP
					)
				),
				esc_html__( 'Plugin activation error', 'vakanssi' ),
				array(
					'response'  => 500,
					'back_link' => true,
				)
			);
		}

		( new \Vakanssi\Core\Activator() )->activate();
	}
);

register_deactivation_hook(
	__FILE__,
	// $network_wide is WordPress's own argument and must be forwarded: without
	// it, a network deactivation cleared cron on the network-admin site only and
	// left every other site of the network scheduling vakanssi/cron/* forever.
	static function ( $network_wide = false ) {
		( new \Vakanssi\Core\Deactivator() )->deactivate( (bool) $network_wide );
	}
);

/*
 * ---------------------------------------------------------------------------
 * Boot.
 *
 * Build the container, register core services, and load active modules on
 * `plugins_loaded` so everything is wired before `init`. `vakanssi()` exposes the
 * singleton plugin/container to the rest of the codebase and to extensions.
 * ---------------------------------------------------------------------------
 */
add_action(
	'plugins_loaded',
	static function () {
		vakanssi()->boot();
	},
	5
);
