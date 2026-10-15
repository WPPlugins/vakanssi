<?php
/**
 * Where WordPress's own code lives, found without the path constants.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The WordPress.org review asks plugins to determine file locations with
 * WordPress functions rather than its internal path constants. Core has no
 * function that names its own install directory (`get_home_path()` names the
 * site's home, which is a different directory on a WordPress-in-a-subfolder or
 * Bedrock-style install, and derives it from the request under WP-CLI). So the
 * directory is read from where core declared one of its own functions:
 * PHP records the file of every function, and `add_action()` is always loaded
 * from `wp-includes/plugin.php`.
 */
final class WordPressDirs {

	/**
	 * The directory of the file that declares a function.
	 *
	 * @param string $function Function name.
	 * @return string Normalised directory with no trailing slash, or '' when
	 *                the function is not defined or has no file.
	 */
	public static function declaring_dir( $function ) {
		$file = '';
		if ( function_exists( $function ) ) {
			try {
				$file = ( new \ReflectionFunction( $function ) )->getFileName();
			} catch ( \ReflectionException $e ) {
				$file = '';
			}
		}

		if ( ! is_string( $file ) || '' === $file ) {
			return '';
		}

		return untrailingslashit( wp_normalize_path( dirname( $file ) ) );
	}

	/**
	 * The WordPress install directory: the one holding `wp-includes`.
	 *
	 * Taken only from a directory actually named `wp-includes`, so an unusual
	 * layout answers '' rather than a wrong directory.
	 *
	 * @return string Normalised directory with no trailing slash, or ''.
	 */
	public static function install_dir() {
		$includes = self::declaring_dir( 'add_action' );
		if ( '' === $includes || 'wp-includes' !== basename( $includes ) ) {
			return '';
		}

		return untrailingslashit( wp_normalize_path( dirname( $includes ) ) );
	}
}
