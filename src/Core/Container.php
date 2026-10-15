<?php
/**
 * Lightweight dependency-injection container.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Core;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A small PSR-11-shaped service container.
 *
 * Supports transient bindings (`bind`) and shared singletons (`singleton`),
 * plus direct instance registration. Factories receive the container so they
 * can resolve their own dependencies. Kept intentionally tiny and dependency-
 * free: no third-party packages ship with the plugin.
 *
 * @internal Not part of the public API; may change without a major-version bump.
 */
class Container {

	/**
	 * Registered factories, keyed by service id.
	 *
	 * @var array<string, callable>
	 */
	private $factories = array();

	/**
	 * Service ids that should be resolved once and shared.
	 *
	 * @var array<string, bool>
	 */
	private $shared = array();

	/**
	 * Resolved shared instances, keyed by service id.
	 *
	 * @var array<string, mixed>
	 */
	private $instances = array();

	/**
	 * Register a transient binding (new instance on each resolve).
	 *
	 * @param string   $id      Service identifier.
	 * @param callable $factory Factory receiving the container, returning the service.
	 * @return void
	 */
	public function bind( $id, callable $factory ) {
		unset( $this->instances[ $id ] );
		$this->factories[ $id ] = $factory;
		$this->shared[ $id ]    = false;
	}

	/**
	 * Register a shared singleton binding (resolved once, then cached).
	 *
	 * @param string   $id      Service identifier.
	 * @param callable $factory Factory receiving the container, returning the service.
	 * @return void
	 */
	public function singleton( $id, callable $factory ) {
		unset( $this->instances[ $id ] );
		$this->factories[ $id ] = $factory;
		$this->shared[ $id ]    = true;
	}

	/**
	 * Register an already-constructed instance as a shared service.
	 *
	 * @param string $id       Service identifier.
	 * @param mixed  $instance The instance to store.
	 * @return mixed The stored instance, for fluent use.
	 */
	public function instance( $id, $instance ) {
		$this->instances[ $id ] = $instance;
		$this->shared[ $id ]    = true;

		return $instance;
	}

	/**
	 * Drop a registered service and any cached instance of it.
	 *
	 * Exists so a test can reproduce a site where an optional service is not
	 * registered at all, and cover the code that has to cope with that: a 500
	 * on a REST route once reached production because nothing could.
	 *
	 * @param string $id Service identifier.
	 * @return void
	 */
	public function forget( $id ) {
		unset( $this->factories[ $id ], $this->instances[ $id ] );
	}

	/**
	 * Whether a service id is known to the container.
	 *
	 * @param string $id Service identifier.
	 * @return bool
	 */
	public function has( $id ) {
		return isset( $this->factories[ $id ] ) || isset( $this->instances[ $id ] );
	}

	/**
	 * Resolve a service by id.
	 *
	 * @param string $id Service identifier.
	 * @return mixed The resolved service.
	 *
	 * @throws \RuntimeException When the id is not registered.
	 */
	public function get( $id ) {
		// Return a cached shared instance when present.
		if ( isset( $this->instances[ $id ] ) ) {
			return $this->instances[ $id ];
		}

		if ( ! isset( $this->factories[ $id ] ) ) {
			// Exception messages are diagnostic text, not HTML output; esc_html()
			// on $id here is a no-op on a service key and exists only to satisfy
			// the sniff.
			throw new \RuntimeException(
				sprintf( 'Vakanssi container: unknown service "%s".', esc_html( $id ) )
			);
		}

		$service = call_user_func( $this->factories[ $id ], $this );

		// Cache shared services for subsequent resolves.
		if ( ! empty( $this->shared[ $id ] ) ) {
			$this->instances[ $id ] = $service;
		}

		return $service;
	}
}
