<?php
/**
 * Role & capability installer.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Installs and removes the plugin's custom roles and grants administrators the
 * full capability set.
 *
 * Both operations are idempotent: {@see install()} refreshes roles so capability
 * changes ship cleanly on upgrade, and administrators are always re-granted every
 * capability so an upgrade can never lock the site owner out of the ATS.
 */
class Roles {

	/**
	 * Role revision. Bump when the role/capability map changes so the upgrade
	 * routine re-syncs roles independently of the plugin version.
	 */
	const VERSION = '5';

	/**
	 * Legacy role keys from the plugin's former "wpats" and "hirepress" slugs,
	 * mapped to their current equivalents. Retired on upgrade — users on them
	 * are reassigned to the replacement first — so a brand rename doesn't leave
	 * duplicate roles lingering in the database forever.
	 *
	 * @var array<string, string>
	 */
	const LEGACY_ROLE_MAP = array(
		'wpats_recruiter'          => 'vakanssi_recruiter',
		'wpats_hiring_manager'     => 'vakanssi_hiring_manager',
		'wpats_hr'                 => 'vakanssi_hr',
		'hirepress_recruiter'      => 'vakanssi_recruiter',
		'hirepress_hiring_manager' => 'vakanssi_hiring_manager',
		'hirepress_hr'             => 'vakanssi_hr',
	);

	/**
	 * Brand tokens from former plugin slugs. Any capability whose name contains
	 * one of these is plugin-owned cruft from before a rename (e.g.
	 * `hirepress_view_applications`, `edit_hirepress_job`) and is swept from
	 * every role on upgrade. A DB-side `wp search-replace` rewrites serialized
	 * VALUES but not serialized array KEYS, so renamed installs keep the old
	 * cap keys until this sweep runs.
	 *
	 * @var array<string>
	 */
	const LEGACY_CAP_TOKENS = array( 'wpats', 'hirepress' );

	/**
	 * Capability definitions.
	 *
	 * @var Capabilities
	 */
	private $capabilities;

	/**
	 * Constructor.
	 *
	 * @param Capabilities $capabilities Capability definitions.
	 */
	public function __construct( Capabilities $capabilities ) {
		$this->capabilities = $capabilities;
	}

	/**
	 * The role revision to store once roles are in sync: {@see VERSION} plus a
	 * short fingerprint of the capabilities this copy installs. A copy that
	 * installs a different set (an update that adds or drops one) then
	 * re-syncs roles on its first request, even when VERSION is unchanged.
	 *
	 * @return string
	 */
	public function revision() {
		return self::VERSION . ':' . substr( md5( implode( ',', $this->capabilities->all() ) ), 0, 8 );
	}

	/**
	 * Create/sync custom roles and grant all caps to administrators.
	 *
	 * Non-destructive: a missing role is created, and for existing roles only the
	 * plugin's OWN capabilities are reconciled (desired caps added, plugin-owned
	 * caps the role should no longer have removed). Capabilities granted by the
	 * site owner or other plugins are left untouched, so upgrades never wipe
	 * customisations.
	 *
	 * @return void
	 */
	public function install() {
		$owned = array_merge( $this->capabilities->all(), $this->capabilities->retired() );

		foreach ( $this->capabilities->role_map() as $role_key => $definition ) {
			$role = get_role( $role_key );
			if ( ! $role ) {
				$role = add_role( $role_key, $definition['label'], array( 'read' => true ) );
			}
			if ( ! $role ) {
				continue;
			}

			$desired = array_fill_keys( $definition['caps'], true );

			// Grant the caps this role should have.
			$role->add_cap( 'read' );
			foreach ( $definition['caps'] as $cap ) {
				$role->add_cap( $cap );
			}

			// Remove only plugin-owned caps this role should no longer have.
			foreach ( $owned as $cap ) {
				if ( ! isset( $desired[ $cap ] ) && $role->has_cap( $cap ) ) {
					$role->remove_cap( $cap );
				}
			}
		}

		$this->grant_admin_caps();
		$this->remove_retired_admin_caps();
		$this->remove_legacy_roles();
		$this->remove_legacy_caps();
	}

	/**
	 * Take capabilities this copy does not install off the administrator role,
	 * so a cap granted for a feature that is not present does not linger.
	 *
	 * @return void
	 */
	private function remove_retired_admin_caps() {
		$admin = get_role( 'administrator' );
		if ( ! $admin ) {
			return;
		}

		foreach ( $this->capabilities->retired() as $cap ) {
			$admin->remove_cap( $cap );
		}
	}

	/**
	 * Sweep capabilities left over from the plugin's former slugs off every
	 * role. Only caps whose name contains a {@see self::LEGACY_CAP_TOKENS}
	 * token are touched, so third-party capabilities are never affected.
	 *
	 * @return void
	 */
	private function remove_legacy_caps() {
		foreach ( array_keys( wp_roles()->roles ) as $role_key ) {
			$role = get_role( $role_key );
			if ( ! $role ) {
				continue;
			}

			foreach ( array_keys( $role->capabilities ) as $cap ) {
				foreach ( self::LEGACY_CAP_TOKENS as $token ) {
					if ( false !== strpos( (string) $cap, $token ) ) {
						$role->remove_cap( $cap );
						break;
					}
				}
			}
		}
	}

	/**
	 * Retire legacy `wpats_*` roles left over from the plugin's former slug.
	 *
	 * Runs as part of {@see install()} (so it fires on activation and on every
	 * role-version bump). Each legacy role is only removed once its current
	 * replacement exists to receive users, and any user still holding it is
	 * reassigned first — so a rename never strips anyone of access.
	 *
	 * @return void
	 */
	private function remove_legacy_roles() {
		foreach ( self::LEGACY_ROLE_MAP as $old_key => $new_key ) {
			if ( ! get_role( $old_key ) || ! get_role( $new_key ) ) {
				continue;
			}

			$users = get_users(
				array(
					'role'   => $old_key,
					'fields' => array( 'ID' ),
				)
			);
			foreach ( $users as $user ) {
				$wp_user = new \WP_User( (int) $user->ID );
				$wp_user->add_role( $new_key );
				$wp_user->remove_role( $old_key );
			}

			remove_role( $old_key );
		}
	}

	/**
	 * Remove custom roles and strip the plugin's caps from administrators.
	 *
	 * @return void
	 */
	public function uninstall() {
		$role_keys = array_merge(
			array_keys( $this->capabilities->role_map() ),
			array_keys( self::LEGACY_ROLE_MAP )
		);
		foreach ( $role_keys as $role_key ) {
			remove_role( $role_key );
		}

		$admin = get_role( 'administrator' );
		if ( $admin ) {
			foreach ( array_merge( $this->capabilities->all(), $this->capabilities->retired() ) as $cap ) {
				$admin->remove_cap( $cap );
			}
		}
	}

	/**
	 * Grant every custom capability to the administrator role.
	 *
	 * @return void
	 */
	private function grant_admin_caps() {
		$admin = get_role( 'administrator' );
		if ( ! $admin ) {
			return;
		}

		foreach ( $this->capabilities->all() as $cap ) {
			$admin->add_cap( $cap );
		}
	}
}
