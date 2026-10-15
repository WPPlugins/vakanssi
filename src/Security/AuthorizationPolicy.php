<?php
/**
 * Authorization policy.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Security;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The single decision point for "can this user perform this action on this object?".
 *
 * Feature code asks {@see can()} with a semantic action (e.g. `move_application`)
 * rather than calling `current_user_can()` with a raw capability. That indirection
 * gives a site one place to add object-level rules, via the
 * `vakanssi/authz/can` filter, without rewriting every call site. The default
 * policy is capability-only.
 */
class AuthorizationPolicy {

	/**
	 * Cached action => capability map.
	 *
	 * @var array<string, string>|null
	 */
	private $map_cache = null;

	/**
	 * Whether the user may perform an action, optionally on a specific object.
	 *
	 * @param int|\WP_User|null $user   User id, WP_User, or null for the current user.
	 * @param string            $action Semantic action key (e.g. `move_application`).
	 * @param mixed             $object Optional subject (application id, job id, …).
	 * @return bool
	 */
	public function can( $user, $action, $object = null ) {
		$capability = $this->capability_for( $action );
		$allowed    = $capability ? $this->user_can( $user, $capability ) : false;

		/**
		 * Filter the authorization decision, enabling object-level scoping.
		 *
		 * Return false to deny even when the capability is held (e.g. the user is
		 * not on the hiring team for this application).
		 *
		 * @param bool              $allowed    Capability-level decision.
		 * @param string            $action     The semantic action.
		 * @param mixed             $object     The subject object/id.
		 * @param int|\WP_User|null $user       The acting user.
		 * @param string|null       $capability The mapped capability.
		 */
		return (bool) apply_filters( 'vakanssi/authz/can', $allowed, $action, $object, $user, $capability );
	}

	/**
	 * Filter a list of objects down to those a user may act on for an action.
	 *
	 * Bulk operations MUST route every selected object through this (not a single
	 * blanket capability check), so object-level scoping added via
	 * `vakanssi/authz/can` is honoured per item rather than bypassed.
	 *
	 * @param int|\WP_User|null $user    User reference.
	 * @param string            $action  Semantic action key.
	 * @param array<int, mixed> $objects Candidate objects/ids.
	 * @return array<int, mixed> The subset the user is allowed to act on.
	 */
	public function filter_allowed( $user, $action, array $objects ) {
		$allowed = array();
		foreach ( $objects as $object ) {
			if ( $this->can( $user, $action, $object ) ) {
				$allowed[] = $object;
			}
		}

		return $allowed;
	}

	/**
	 * Map a semantic action to its backing capability (null when unknown).
	 *
	 * @param string $action Action key.
	 * @return string|null
	 */
	public function capability_for( $action ) {
		$map = $this->action_capability_map();

		return isset( $map[ $action ] ) ? $map[ $action ] : null;
	}

	/**
	 * The action => capability map (filterable, cached per policy instance: the shared authz service reads it once, and code paths that build their own instance read it again).
	 *
	 * @return array<string, string>
	 */
	private function action_capability_map() {
		if ( null === $this->map_cache ) {
			$map = array(
				'view_applications'    => Capabilities::VIEW_APPLICATIONS,
				'edit_application'     => Capabilities::EDIT_APPLICATION,
				'move_application'     => Capabilities::MOVE_APPLICATION,
				'evaluate_application' => Capabilities::EVALUATE_APPLICATION,
				'schedule_interview'   => Capabilities::SCHEDULE_INTERVIEW,
				'collaborate'          => Capabilities::COLLABORATE,
				'delete_application'   => Capabilities::DELETE_APPLICATION,
				'manage_pipeline'      => Capabilities::MANAGE_PIPELINE,
				'manage_jobs'          => Capabilities::MANAGE_JOBS,
				'view_reports'         => Capabilities::VIEW_REPORTS,
				'export_data'          => Capabilities::EXPORT_DATA,
				'manage_settings'      => Capabilities::MANAGE_SETTINGS,
			);

			/**
			 * Filter the action => capability map (e.g. to add custom actions).
			 *
			 * @param array<string, string> $map The action map.
			 */
			$this->map_cache = (array) apply_filters( 'vakanssi/authz/action_map', $map );
		}

		return $this->map_cache;
	}

	/**
	 * Resolve a capability check against a user reference.
	 *
	 * @param int|\WP_User|null $user       User id, WP_User, or null for current user.
	 * @param string            $capability Capability to check.
	 * @return bool
	 */
	private function user_can( $user, $capability ) {
		if ( $user instanceof \WP_User ) {
			return user_can( $user, $capability );
		}
		if ( is_numeric( $user ) && (int) $user > 0 ) {
			return user_can( (int) $user, $capability );
		}

		return current_user_can( $capability );
	}
}
