<?php
/**
 * Resolved module state.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Core\Modules;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Immutable snapshot of why a module is (in)active.
 *
 * A single boolean cannot distinguish "the admin turned it off" from "a
 * dependency is not running". Tracking each lets the UI explain itself and
 * keeps the admin's enabled preference while a dependency blocks the module,
 * instead of silently flipping their toggle.
 */
final class ModuleState {

	const REASON_NONE       = '';
	const REASON_DISABLED   = 'disabled';
	const REASON_DEPENDENCY = 'dependency';
	const REASON_MISSING    = 'missing_dependency';
	const REASON_CYCLE      = 'dependency_cycle';
	const REASON_UNKNOWN    = 'unknown_module';

	/**
	 * Module id.
	 *
	 * @var string
	 */
	private $id;

	/**
	 * Admin's stored/default enabled preference (independent of dependencies).
	 *
	 * @var bool
	 */
	private $configured_enabled;

	/**
	 * Whether every dependency resolved active.
	 *
	 * @var bool
	 */
	private $dependencies_met;

	/**
	 * Effective active state.
	 *
	 * @var bool
	 */
	private $active;

	/**
	 * Reason the module is inactive (one of the REASON_* constants).
	 *
	 * @var string
	 */
	private $reason;

	/**
	 * Constructor.
	 *
	 * @param string $id                 Module id.
	 * @param bool   $configured_enabled Admin preference.
	 * @param bool   $dependencies_met   Dependency availability.
	 * @param string $reason             Inactive reason (REASON_* constant).
	 */
	public function __construct( $id, $configured_enabled, $dependencies_met, $reason ) {
		$this->id                 = (string) $id;
		$this->configured_enabled = (bool) $configured_enabled;
		$this->dependencies_met   = (bool) $dependencies_met;
		$this->reason             = (string) $reason;
		$this->active             = self::REASON_NONE === $this->reason;
	}

	/**
	 * Build the state for an unknown (unregistered) module id.
	 *
	 * @param string $id Module id.
	 * @return ModuleState
	 */
	public static function unknown( $id ) {
		$state = new self( $id, false, false, self::REASON_UNKNOWN );
		return $state;
	}

	/**
	 * Module id.
	 *
	 * @return string
	 */
	public function id() {
		return $this->id;
	}

	/**
	 * Effective active state.
	 *
	 * @return bool
	 */
	public function is_active() {
		return $this->active;
	}

	/**
	 * Admin's stored/default enabled preference.
	 *
	 * @return bool
	 */
	public function is_configured_enabled() {
		return $this->configured_enabled;
	}

	/**
	 * Whether dependencies resolved active.
	 *
	 * @return bool
	 */
	public function dependencies_met() {
		return $this->dependencies_met;
	}

	/**
	 * Machine reason for inactivity (REASON_* constant; empty when active).
	 *
	 * @return string
	 */
	public function reason() {
		return $this->reason;
	}

	/**
	 * Human-readable, translated status label for the admin UI.
	 *
	 * @return string
	 */
	public function label() {
		switch ( $this->reason ) {
			case self::REASON_NONE:
				return __( 'Active', 'vakanssi' );
			case self::REASON_DISABLED:
				return __( 'Disabled', 'vakanssi' );
			case self::REASON_DEPENDENCY:
				return __( 'Blocked: a required module is inactive', 'vakanssi' );
			case self::REASON_MISSING:
				return __( 'Blocked: a required module is missing', 'vakanssi' );
			case self::REASON_CYCLE:
				return __( 'Blocked: dependency cycle', 'vakanssi' );
			default:
				return __( 'Unavailable', 'vakanssi' );
		}
	}
}
