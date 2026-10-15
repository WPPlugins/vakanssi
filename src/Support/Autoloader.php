<?php
/**
 * PSR-4 autoloader.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Minimal, dependency-free PSR-4 autoloader.
 *
 * Maps a namespace prefix to a base directory and lazily requires class files.
 * Used in place of Composer's autoloader so the plugin runs on hosts without a
 * build step. Composer remains the dev-time tool for phpcs/phpunit only.
 */
final class Autoloader {

	/**
	 * Class files this autoloader refuses to load, relative to the base dir
	 * (no extension). Each declares a class extending a base class that only
	 * the page builder itself ships (`\Elementor\Widget_Base`,
	 * `ET_Builder_Module`), so autoloading one on a site without that builder
	 * is an immediate fatal — a plain `class_exists( $fqcn )` from a support
	 * snippet or debug probe would take the whole site down.
	 * {@see \Vakanssi\Modules\Jobs\Builders\BuilderIntegrations} require's
	 * each file explicitly inside the builder's own registration hook,
	 * behind a presence check, which is the only path that may load them.
	 *
	 * @var array<int, string>
	 */
	const BUILDER_SHELLS = array(
		'Modules/Jobs/Builders/DiviJobsModule',
		'Modules/Jobs/Builders/ElementorJobsWidget',
		'Modules/Jobs/Builders/ElementorApplyWidget',
		'Modules/Jobs/Builders/ElementorJobDetailsWidget',
	);

	/**
	 * Namespace prefix this autoloader is responsible for (e.g. `Vakanssi\`).
	 *
	 * @var string
	 */
	private $prefix;

	/**
	 * Base directory for the namespace prefix, with trailing slash.
	 *
	 * @var string
	 */
	private $base_dir;

	/**
	 * Constructor.
	 *
	 * @param string $prefix   Namespace prefix, e.g. `Vakanssi\`.
	 * @param string $base_dir Absolute base directory for the prefix.
	 */
	public function __construct( $prefix, $base_dir ) {
		$this->prefix   = ltrim( $prefix, '\\' );
		$this->base_dir = rtrim( $base_dir, '/\\' ) . '/';
	}

	/**
	 * Register this autoloader with the SPL stack.
	 *
	 * @return void
	 */
	public function register() {
		spl_autoload_register( array( $this, 'load_class' ) );
	}

	/**
	 * Resolve and require the file for a fully-qualified class name.
	 *
	 * @param string $class Fully-qualified class name being loaded.
	 * @return void
	 */
	public function load_class( $class ) {
		$class = ltrim( $class, '\\' );

		// Only handle classes within our prefix.
		if ( 0 !== strpos( $class, $this->prefix ) ) {
			return;
		}

		// Strip the prefix and convert namespace separators to directories.
		$relative = substr( $class, strlen( $this->prefix ) );
		$relative = str_replace( '\\', '/', $relative );

		if ( in_array( $relative, self::BUILDER_SHELLS, true ) ) {
			return;
		}

		$path = $this->base_dir . $relative . '.php';

		if ( is_readable( $path ) ) {
			require_once $path;
		}
	}
}
