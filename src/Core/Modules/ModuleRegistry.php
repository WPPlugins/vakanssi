<?php
/**
 * Module registry & loader.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Core\Modules;

use Vakanssi\Core\Container;
use Vakanssi\Modules\Core\CoreModule;
use Vakanssi\Modules\Email\EmailModule;
use Vakanssi\Modules\Import\Csv\CsvImportModule;
use Vakanssi\Modules\Import\ImportModule;
use Vakanssi\Modules\Intake\IntakeModule;
use Vakanssi\Modules\Interviews\InterviewsModule;
use Vakanssi\Modules\Jobs\JobsModule;
use Vakanssi\Modules\Notes\NotesModule;
use Vakanssi\Modules\Pipeline\PipelineModule;
use Vakanssi\Modules\Privacy\PrivacyModule;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Discovers and boots feature modules.
 *
 * A module is active only when BOTH of these hold:
 *   1. the admin toggle is on (or the module is non-togglable / core);
 *   2. every declared dependency is itself active.
 *
 * Resolution is cycle-safe: a dependency cycle is detected and reported rather
 * than recursing into a stack overflow, and the offending modules are marked
 * inactive with a clear reason. Duplicate module ids are rejected (first
 * registration wins) and surfaced as a diagnostic. Each dimension of a module's
 * status is exposed via {@see ModuleState} so the UI can explain itself.
 *
 * @internal Use the `vakanssi/modules/register` hook to add modules; the registry
 *           class itself is not part of the public API.
 */
class ModuleRegistry {

	/**
	 * Option key storing the admin toggle overrides (id => bool).
	 */
	const OPTION = 'modules';

	/**
	 * Service container.
	 *
	 * @var Container
	 */
	private $container;

	/**
	 * Registered modules keyed by id.
	 *
	 * @var array<string, ModuleInterface>
	 */
	private $modules = array();

	/**
	 * Whether discovery has run.
	 *
	 * @var bool
	 */
	private $discovered = false;

	/**
	 * Memoised resolved states, keyed by module id.
	 *
	 * @var array<string, ModuleState>
	 */
	private $states = array();

	/**
	 * Ids currently being resolved (the recursion stack), for cycle detection.
	 *
	 * @var array<string, bool>
	 */
	private $resolving = array();

	/**
	 * Diagnostics gathered during resolution (deduplicated), each a callable
	 * that returns its translated message.
	 *
	 * @var array<string, callable>
	 */
	private $diagnostics = array();

	/**
	 * Modules whose boot() threw during the most recent {@see load()}, keyed by
	 * module id => exception message. Reset on every load() call.
	 *
	 * @var array<string, string>
	 */
	private $boot_failures = array();

	/**
	 * Ids of the modules whose boot() completed during the most recent
	 * {@see load()}, in boot order. Reset on every load() call.
	 *
	 * @var string[]
	 */
	private $booted = array();

	/**
	 * Constructor.
	 *
	 * @param Container $container Service container.
	 */
	public function __construct( Container $container ) {
		$this->container = $container;
	}

	/**
	 * Register a module instance. First registration of an id wins.
	 *
	 * @param ModuleInterface $module Module to register.
	 * @return bool Whether the module was registered (false if the id was taken).
	 */
	public function register( ModuleInterface $module ) {
		$id = $module->id();

		if ( isset( $this->modules[ $id ] ) ) {
			$this->add_diagnostic(
				'duplicate:' . $id,
				static function () use ( $id ) {
					return sprintf(
						/* translators: %s: module id. */
						__( 'Duplicate module id "%s" ignored; the first registration is kept.', 'vakanssi' ),
						$id
					);
				}
			);
			return false;
		}

		$this->modules[ $id ] = $module;
		$this->reset_resolution();

		return true;
	}

	/**
	 * Discover built-in modules and let extensions register their own.
	 *
	 * @return void
	 */
	public function discover() {
		if ( $this->discovered ) {
			return;
		}
		$this->discovered = true;

		$this->register_builtin_modules();

		// A third-party callback on this hook must not be able to abort discovery
		// for the rest of the site — isolate it the same way a module's own
		// boot() is isolated below, and record it through the same diagnostics
		// channel.
		try {
			$this->fire_register_hook();
		} catch ( \Throwable $e ) {
			$class   = get_class( $e );
			$message = $e->getMessage();
			$this->add_diagnostic(
				'register-hook-failed:' . $class,
				static function () use ( $class, $message ) {
					return sprintf(
						/* translators: 1: exception class, 2: exception message. */
						__( 'A third-party module registration callback failed (%1$s): %2$s', 'vakanssi' ),
						$class,
						$message
					);
				}
			);
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- deliberate fault-isolation logging; no dedicated logger exists for boot-time failures.
			error_log( 'vakanssi: vakanssi/modules/register callback failed: ' . $e->getMessage() );
		}
	}

	/**
	 * Register the plugin's built-in modules.
	 *
	 * Isolated into its own method (rather than inlining the registrations in
	 * {@see discover()}) so integration tests can swap in a minimal, controlled
	 * module set — real do_action() dispatch and the real boot loop can then be
	 * exercised against test doubles without also constructing and booting the
	 * entire real module set a second time in the same request.
	 *
	 * @return void
	 */
	protected function register_builtin_modules() {
		$this->register( new CoreModule() );
		$this->register( new JobsModule() );
		$this->register( new IntakeModule() );
		$this->register( new PipelineModule() );
		$this->register( new NotesModule() );
		$this->register( new InterviewsModule() );
		$this->register( new EmailModule() );
		$this->register( new PrivacyModule() );
		$this->register( new ImportModule() );
		$this->register( new CsvImportModule() );

	}

	/**
	 * Fire the `vakanssi/modules/register` extension hook.
	 *
	 * Isolated into its own method (rather than inlining `do_action()` in
	 * {@see discover()}) purely so tests can simulate a throwing callback; hooks
	 * never fire in the WP-free unit bootstrap, so there is no other way to
	 * exercise the surrounding try/catch there.
	 *
	 * @return void
	 */
	protected function fire_register_hook() {
		/**
		 * Filter the registered modules, allowing extensions to add their own.
		 *
		 * @param ModuleRegistry $registry The registry instance.
		 */
		do_action( 'vakanssi/modules/register', $this );
	}

	/**
	 * Boot every active module in dependency order.
	 *
	 * A module that throws during boot() is isolated: the exception is caught,
	 * recorded as a diagnostic and a boot failure (for the admin notice), and
	 * the remaining modules still boot. One broken module must never take down
	 * the rest of the site.
	 *
	 * @return void
	 */
	public function load() {
		$this->discover();

		$this->boot_failures = array();
		$this->booted        = array();
		$this->clear_diagnostics( array( 'boot-failed:' ) );

		foreach ( $this->resolve_boot_order() as $module ) {
			if ( ! $this->state( $module->id() )->is_active() ) {
				continue;
			}

			try {
				$module->boot( $this->container );
				$this->booted[] = $module->id();
			} catch ( \Throwable $e ) {
				$this->boot_failures[ $module->id() ] = $e->getMessage();
				$failed_id                            = $module->id();
				$class                                = get_class( $e );
				$message                              = $e->getMessage();
				$this->add_diagnostic(
					'boot-failed:' . $failed_id,
					static function () use ( $failed_id, $class, $message ) {
						return sprintf(
							/* translators: 1: module id, 2: exception class, 3: exception message. */
							__( 'Module "%1$s" failed to boot (%2$s): %3$s', 'vakanssi' ),
							$failed_id,
							$class,
							$message
						);
					}
				);
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- deliberate fault-isolation logging; no dedicated logger exists for boot-time failures.
				error_log( sprintf( 'vakanssi: module "%s" failed to boot: %s', $module->id(), $e->getMessage() ) );
			}
		}

		/**
		 * Fires after active modules have booted.
		 *
		 * @param ModuleRegistry $registry The registry instance.
		 */
		do_action( 'vakanssi/modules/loaded', $this );
	}

	/**
	 * Module ids whose boot() threw during the most recent {@see load()}, keyed
	 * by id => exception message. Empty when nothing failed or load() has not
	 * run yet.
	 *
	 * @return array<string, string>
	 */
	public function boot_failures() {
		return $this->boot_failures;
	}

	/**
	 * Ids of the modules that booted during the most recent {@see load()}, in
	 * boot order: what is running in this request, as opposed to the stored
	 * toggles. Empty when load() has not run yet.
	 *
	 * @return string[]
	 */
	public function booted() {
		return $this->booted;
	}

	/**
	 * All registered modules, keyed by id.
	 *
	 * @return array<string, ModuleInterface>
	 */
	public function all() {
		$this->discover();

		return $this->modules;
	}

	/**
	 * Get a single module by id.
	 *
	 * @param string $id Module id.
	 * @return ModuleInterface|null
	 */
	public function get( $id ) {
		$this->discover();

		return isset( $this->modules[ $id ] ) ? $this->modules[ $id ] : null;
	}

	/**
	 * Resolve the full {@see ModuleState} for a module id (cycle-safe, memoised).
	 *
	 * @param string $id Module id.
	 * @return ModuleState
	 */
	public function state( $id ) {
		$this->discover();

		if ( isset( $this->states[ $id ] ) ) {
			return $this->states[ $id ];
		}

		$module = isset( $this->modules[ $id ] ) ? $this->modules[ $id ] : null;
		if ( null === $module ) {
			$this->states[ $id ] = ModuleState::unknown( $id );
			return $this->states[ $id ];
		}

		// Re-entry while already resolving this id means a dependency cycle. Return
		// a transient cycle state WITHOUT memoising, so the outer frame computes
		// the real (also-inactive) state for this id.
		if ( isset( $this->resolving[ $id ] ) ) {
			$this->add_diagnostic(
				'cycle:' . $id,
				static function () use ( $id ) {
					return sprintf(
						/* translators: %s: module id. */
						__( 'Dependency cycle detected involving module "%s"; it has been disabled.', 'vakanssi' ),
						$id
					);
				}
			);
			return new ModuleState( $id, true, false, ModuleState::REASON_CYCLE );
		}

		$this->resolving[ $id ] = true;

		$configured = $this->is_toggled_on( $module );
		$dep_reason = ModuleState::REASON_NONE;

		foreach ( $module->dependencies() as $dependency_id ) {
			if ( ! isset( $this->modules[ $dependency_id ] ) ) {
				$dep_reason = ModuleState::REASON_MISSING;
				$this->add_diagnostic(
					'missing:' . $id . '>' . $dependency_id,
					static function () use ( $id, $dependency_id ) {
						return sprintf(
							/* translators: 1: module id, 2: missing dependency id. */
							__( 'Module "%1$s" depends on unknown module "%2$s".', 'vakanssi' ),
							$id,
							$dependency_id
						);
					}
				);
				break;
			}

			$dependency_state = $this->state( $dependency_id );
			if ( ! $dependency_state->is_active() ) {
				$dep_reason = ModuleState::REASON_CYCLE === $dependency_state->reason()
					? ModuleState::REASON_CYCLE
					: ModuleState::REASON_DEPENDENCY;
				break;
			}
		}

		unset( $this->resolving[ $id ] );

		$reason = $this->effective_reason( $configured, $dep_reason );
		$state = new ModuleState( $id, $configured, ModuleState::REASON_NONE === $dep_reason, $reason );

		$this->states[ $id ] = $state;

		return $state;
	}

	/**
	 * Whether a module is currently active (admin toggle and dependencies).
	 *
	 * @param string $id Module id.
	 * @return bool
	 */
	public function is_active( $id ) {
		return $this->state( $id )->is_active();
	}

	/**
	 * Whether `$id` names a real module whose switch an admin may flip.
	 *
	 * {@see set_active()} already refuses anything else, but it reports that
	 * refusal through the same return value it uses for "the option was
	 * written", and `update_option()` returns false when the value is
	 * unchanged. So the setter's return cannot distinguish "refused" from
	 * "already in that state", and a caller that branched on it would report
	 * failure on an ordinary double submit. Validate first instead.
	 *
	 * @param string $id Module id.
	 * @return bool
	 */
	public function can_toggle( $id ) {
		$module = $this->get( $id );

		return null !== $module && $module->is_togglable();
	}

	/**
	 * The declared dependencies of `$id` that are themselves not active.
	 *
	 * {@see state()} computes this and then throws the identity away, keeping
	 * only REASON_DEPENDENCY. That is enough to disable the module and not
	 * enough to tell an operator anything useful: "Notes is off" is a fact,
	 * "Notes is off because Applications is off" is an instruction.
	 *
	 * Unlike the resolver's loop, this does not stop at the first blocker:
	 * a screen naming only one of two would send someone round twice.
	 *
	 * @param string $id Module id.
	 * @return string[] Blocking dependency ids, in declaration order. Empty
	 *                  when nothing is blocking, or the module is unknown.
	 */
	public function blocking_dependencies( $id ) {
		$this->discover();

		$module = isset( $this->modules[ $id ] ) ? $this->modules[ $id ] : null;
		if ( null === $module ) {
			return array();
		}

		$blocking = array();
		foreach ( $module->dependencies() as $dependency_id ) {
			if ( ! isset( $this->modules[ $dependency_id ] ) || ! $this->state( $dependency_id )->is_active() ) {
				$blocking[] = $dependency_id;
			}
		}

		return $blocking;
	}

	/**
	 * The modules that declare `$id` as a dependency (the reverse edge).
	 *
	 * The declared graph is only ever walked forwards, so nothing could answer
	 * "what else does switching this off take with it?" — which is precisely
	 * what an operator needs before flipping a switch. Applications is on by
	 * default, and switching it off silently disables Notes, Interviews and
	 * Import.
	 *
	 * Direct dependents only, not the transitive closure: one hop is what a
	 * warning can usefully name.
	 *
	 * @param string $id Module id.
	 * @return string[] Module ids that depend on `$id`.
	 */
	public function dependents( $id ) {
		$this->discover();

		$dependents = array();
		foreach ( $this->modules as $module_id => $module ) {
			if ( in_array( $id, $module->dependencies(), true ) ) {
				$dependents[] = $module_id;
			}
		}

		return $dependents;
	}

	/**
	 * Diagnostics gathered during resolution (cycles, missing deps, duplicates).
	 *
	 * @return string[]
	 */
	public function diagnostics() {
		$this->discover();

		// Resolve every module so cycle/missing diagnostics are populated.
		foreach ( array_keys( $this->modules ) as $id ) {
			$this->state( $id );
		}

		// Translated here, when someone reads them, not when they were
		// recorded: registration and boot run on plugins_loaded, and a __()
		// call there loads the text domain too early (WordPress 6.7+ logs
		// "_load_textdomain_just_in_time was called incorrectly" on every
		// request while a module is failing).
		$messages = array();
		foreach ( $this->diagnostics as $message ) {
			$messages[] = (string) call_user_func( $message );
		}

		return $messages;
	}

	/**
	 * Persist an admin toggle for a togglable module.
	 *
	 * @param string $id      Module id.
	 * @param bool   $enabled Desired state.
	 * @return bool Whether the option was updated.
	 */
	public function set_active( $id, $enabled ) {
		$module = $this->get( $id );
		if ( null === $module || ! $module->is_togglable() ) {
			return false;
		}

		$overrides        = (array) vakanssi_option( self::OPTION, array() );
		$overrides[ $id ] = (bool) $enabled;

		$this->reset_resolution();

		return vakanssi_update_option( self::OPTION, $overrides );
	}

	/**
	 * Compute the precedence-ordered inactive reason.
	 *
	 * Admin intent (disabled) takes precedence over dependency problems, so the
	 * UI shows the most actionable cause.
	 *
	 * @param bool   $configured Admin enabled preference.
	 * @param string $dep_reason Dependency reason (or REASON_NONE).
	 * @return string
	 */
	private function effective_reason( $configured, $dep_reason ) {
		if ( ! $configured ) {
			return ModuleState::REASON_DISABLED;
		}

		return $dep_reason;
	}

	/**
	 * Whether the admin toggle (or default) is on for a module.
	 *
	 * @param ModuleInterface $module Module.
	 * @return bool
	 */
	private function is_toggled_on( ModuleInterface $module ) {
		// Non-togglable modules (core) are always on.
		if ( ! $module->is_togglable() ) {
			return true;
		}

		$overrides = (array) vakanssi_option( self::OPTION, array() );
		if ( array_key_exists( $module->id(), $overrides ) ) {
			return (bool) $overrides[ $module->id() ];
		}

		return $module->is_default_active();
	}

	/**
	 * Order modules so dependencies boot before dependents.
	 *
	 * Depth-first topological sort. Cycles are tolerated here (the state resolver
	 * is the real guard); this only influences ordering.
	 *
	 * @return ModuleInterface[]
	 */
	private function resolve_boot_order() {
		$ordered = array();
		$visited = array();

		$visit = function ( $id ) use ( &$visit, &$ordered, &$visited ) {
			if ( isset( $visited[ $id ] ) ) {
				return;
			}
			$visited[ $id ] = true;

			$module = isset( $this->modules[ $id ] ) ? $this->modules[ $id ] : null;
			if ( null === $module ) {
				return;
			}

			foreach ( $module->dependencies() as $dependency_id ) {
				$visit( $dependency_id );
			}

			$ordered[] = $module;
		};

		foreach ( array_keys( $this->modules ) as $id ) {
			$visit( $id );
		}

		return $ordered;
	}

	/**
	 * Record a diagnostic, keyed to avoid duplicates.
	 *
	 * @param string   $key     Stable key for de-duplication.
	 * @param callable $message Returns the translated, human-readable message
	 *                          (called only when diagnostics() is read).
	 * @return void
	 */
	private function add_diagnostic( $key, callable $message ) {
		$this->diagnostics[ $key ] = $message;
	}

	/**
	 * Clear memoised resolution state after registrations/toggles change.
	 *
	 * Only the diagnostics resolution recomputes (cycles, missing
	 * dependencies) are cleared. A duplicate id or a failed registration
	 * callback is recorded once, during registration, and a failed boot is
	 * cleared by the next load(); a later registration or toggle must not
	 * erase them.
	 *
	 * @return void
	 */
	private function reset_resolution() {
		$this->states    = array();
		$this->resolving = array();
		$this->clear_diagnostics( array( 'cycle:', 'missing:' ) );
	}

	/**
	 * Drop the diagnostics whose key starts with one of the given prefixes.
	 *
	 * @param string[] $prefixes Key prefixes.
	 * @return void
	 */
	private function clear_diagnostics( array $prefixes ) {
		foreach ( array_keys( $this->diagnostics ) as $key ) {
			foreach ( $prefixes as $prefix ) {
				if ( 0 === strpos( $key, $prefix ) ) {
					unset( $this->diagnostics[ $key ] );
					break;
				}
			}
		}
	}
}
