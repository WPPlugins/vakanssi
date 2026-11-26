<?php
/**
 * Settings-tab registry: lets modules contribute tabs to the shared Settings screen.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Admin;

use Vakanssi\Core\Container;
use Vakanssi\Security\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Collects settings-tab descriptors contributed via the `vakanssi/settings/tabs`
 * action and exposes the current user's visible, ordered tabs.
 *
 * A descriptor: [ 'id' => string, 'label' => string, 'render' => callable,
 *   'capability' => string (default manage_settings),
 *   'priority' => int (default 50) ].
 */
final class SettingsRegistry {

	/**
	 * Service container.
	 *
	 * @var Container
	 */
	private $container;

	/**
	 * Registered tabs, keyed by id.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	private $tabs = array();

	/**
	 * Whether the collection action has fired this request.
	 *
	 * @var bool
	 */
	private $collected = false;

	/**
	 * Constructor.
	 *
	 * @param Container $container Service container.
	 */
	public function __construct( Container $container ) {
		$this->container = $container;
	}

	/**
	 * Let users who hold MANAGE_SETTINGS save a settings group through
	 * options.php. Call it next to every register_setting().
	 *
	 * Core's wp-admin/options.php requires `manage_options` for every group
	 * unless `option_page_capability_{$group}` lowers it, so without this a
	 * role with MANAGE_SETTINGS but not `manage_options` (HR / Compliance)
	 * could open a Settings tab but never save it. HrSettingsSaveTest scans
	 * src/ for register_setting() calls and fails for a group missing this.
	 *
	 * @param string $group Settings group passed to register_setting().
	 * @return void
	 */
	public static function let_settings_managers_save( $group ) {
		add_filter( 'option_page_capability_' . $group, array( __CLASS__, 'settings_capability' ) );
	}

	/**
	 * Filter callback for {@see let_settings_managers_save()}.
	 *
	 * @return string
	 */
	public static function settings_capability() {
		return Capabilities::MANAGE_SETTINGS;
	}

	/**
	 * Register a settings tab (first registration for an id wins).
	 *
	 * @param array<string, mixed> $tab Descriptor.
	 * @return void
	 */
	public function add( array $tab ) {
		if ( empty( $tab['id'] ) || empty( $tab['render'] ) || isset( $this->tabs[ $tab['id'] ] ) ) {
			return;
		}
		$this->tabs[ $tab['id'] ] = wp_parse_args(
			$tab,
			array(
				'capability' => Capabilities::MANAGE_SETTINGS,
				'priority'   => 50,
			)
		);
	}

	/**
	 * Whether a tab is registered at all, whoever may open it.
	 *
	 * {@see tabs()} drops the tabs the current user cannot open, so a tab
	 * missing from it may still exist; this tells the two apart.
	 *
	 * @param string $id Tab id.
	 * @return bool
	 */
	public function has( $id ) {
		$this->tabs();

		return isset( $this->tabs[ (string) $id ] );
	}

	/**
	 * The current user's visible tabs, ordered by priority.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function tabs() {
		if ( ! $this->collected ) {
			$this->collected = true;
			/**
			 * Fires once so modules can contribute settings tabs.
			 *
			 * @param SettingsRegistry $registry This registry.
			 */
			do_action( 'vakanssi/settings/tabs', $this );
		}

		$visible = array_filter(
			$this->tabs,
			static function ( $tab ) {
				return current_user_can( $tab['capability'] );
			}
		);

		uasort(
			$visible,
			static function ( $a, $b ) {
				return $a['priority'] <=> $b['priority'];
			}
		);

		return $visible;
	}
}
