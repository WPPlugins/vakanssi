<?php
/**
 * Module contract.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Core\Modules;

use Vakanssi\Core\Container;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Contract every feature module implements.
 *
 * A module is a self-contained feature unit (Jobs, Intake, Pipeline, …) that the
 * {@see ModuleRegistry} can enable, disable, and lazy-boot. Modules declare
 * metadata and dependencies; the registry decides whether to boot them.
 */
interface ModuleInterface {

	/**
	 * Stable, unique module id (lowercase, hyphenated). Used in option keys and
	 * the public toggle API, so it must not change once shipped.
	 *
	 * @return string
	 */
	public function id();

	/**
	 * Human-readable, translated label.
	 *
	 * @return string
	 */
	public function label();

	/**
	 * Short, translated description for the modules screen.
	 *
	 * @return string
	 */
	public function description();

	/**
	 * Ids of other modules that must be active for this one to boot.
	 *
	 * @return string[]
	 */
	public function dependencies();

	/**
	 * Default toggle state when the admin has never set a preference.
	 *
	 * @return bool
	 */
	public function is_default_active();

	/**
	 * Whether the module can be toggled off in the UI. Core returns false.
	 *
	 * @return bool
	 */
	public function is_togglable();

	/**
	 * Boot the module: register hooks, REST routes, assets. Called only when the
	 * module is active, available, and its dependencies are satisfied.
	 *
	 * @param Container $container Service container.
	 * @return void
	 */
	public function boot( Container $container );
}
