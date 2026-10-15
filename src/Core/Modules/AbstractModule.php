<?php
/**
 * Base module with sensible defaults.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Core\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Convenience base class so concrete modules only override what they need.
 *
 * Defaults describe a togglable, dependency-free, on-by-default module.
 * Concrete modules typically override id/label/description and `boot()`.
 */
abstract class AbstractModule implements ModuleInterface {

	/**
	 * {@inheritDoc}
	 */
	public function dependencies() {
		return array();
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_default_active() {
		return true;
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_togglable() {
		return true;
	}
}
