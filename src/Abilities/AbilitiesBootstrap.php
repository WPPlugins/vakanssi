<?php
/**
 * Wiring for the WordPress Abilities API.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Abilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the plugin's ability category and lets a module hand over the
 * function that registers its abilities.
 *
 * The Abilities API arrived in WordPress 6.9 and the plugin supports 6.6, so
 * on an older WordPress this adds no hook at all: nothing to fire, nothing to
 * call a missing function from.
 *
 * Registration is unconditional on purpose. Core builds the registry once per
 * request, the first time anything asks for it after `init`, so a setting read
 * while registering could not change later in the same process. Each ability
 * decides who may run it in its own permission callback instead.
 */
final class AbilitiesBootstrap {

	/**
	 * The ability category every Vakanssi ability belongs to.
	 */
	const CATEGORY = 'vakanssi';

	/**
	 * Tells whether the Abilities API is loaded.
	 *
	 * @var callable(): bool
	 */
	private $api_check;

	/**
	 * Constructor.
	 *
	 * @param callable|null $api_check Returns whether the Abilities API is
	 *                                 loaded. Tests pass their own; null asks
	 *                                 WordPress.
	 */
	public function __construct( $api_check = null ) {
		$this->api_check = is_callable( $api_check ) ? $api_check : array( __CLASS__, 'core_has_api' );
	}

	/**
	 * Whether this WordPress has the Abilities API functions.
	 *
	 * @return bool
	 */
	public static function core_has_api() {
		return function_exists( 'wp_register_ability' ) && function_exists( 'wp_register_ability_category' ) && function_exists( 'wp_has_ability_category' );
	}

	/**
	 * Whether abilities can be registered here.
	 *
	 * @return bool
	 */
	public function api_available() {
		return (bool) call_user_func( $this->api_check );
	}

	/**
	 * Hook a module's ability registrar, and the category it needs.
	 *
	 * @param callable $registrar Called on `wp_abilities_api_init`; it calls
	 *                            wp_register_ability() for each ability.
	 * @return bool False when the API is missing and nothing was hooked.
	 */
	public function add( callable $registrar ) {
		if ( ! $this->api_available() ) {
			return false;
		}

		// A static callback: a second module adding its abilities finds the
		// category already hooked and does not register it twice.
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_category' ) );
		add_action( 'wp_abilities_api_init', $registrar );

		return true;
	}

	/**
	 * Register the `vakanssi` ability category.
	 *
	 * @return void
	 */
	public static function register_category() {
		if ( ! self::core_has_api() || wp_has_ability_category( self::CATEGORY ) ) {
			return;
		}

		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'Hiring (Vakanssi)', 'vakanssi' ),
				'description' => __( 'Jobs and hiring tasks from the Vakanssi plugin.', 'vakanssi' ),
			)
		);
	}
}
