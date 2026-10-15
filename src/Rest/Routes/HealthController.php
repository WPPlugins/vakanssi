<?php
/**
 * Health-check REST controller.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Rest\Routes;

use Vakanssi\Database\Migrator;
use Vakanssi\Database\Schema;
use Vakanssi\Rest\AbstractController;
use Vakanssi\Security\Capabilities;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A diagnostics endpoint that confirms the foundation is wired correctly.
 *
 * `GET /vakanssi/v1/health` reports plugin/schema versions, whether all custom
 * tables exist, the active module ids, and a diagnostics status. Capability-gated
 * so it never leaks environment detail to anonymous callers.
 */
final class HealthController extends AbstractController {

	/**
	 * {@inheritDoc}
	 */
	public function register() {
		register_rest_route(
			self::NAMESPACE,
			'/health',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'handle' ),
					'permission_callback' => $this->require_cap( Capabilities::MANAGE_SETTINGS ),
				),
			)
		);
	}

	/**
	 * Build the health payload.
	 *
	 * @return \WP_REST_Response
	 */
	public function handle() {
		/** @var Migrator $migrator */
		$migrator = $this->service( 'migrator' );

		$modules = $this->service( 'modules' );
		$active  = array();
		foreach ( $modules->all() as $id => $module ) {
			if ( $modules->is_active( $id ) ) {
				$active[] = $id;
			}
		}

		/** @var \Vakanssi\Security\ProtectedStorage $storage */
		$storage = $this->service( 'storage' );

		// Tables can exist while the UNIQUE indexes that close a duplicate-row
		// race under concurrent writes silently failed to be added (DB
		// permissions, storage limits, …) — Migrator::unique_indexes_exist()
		// already gates version persistence and is consulted by SupportReport,
		// so health here must fail the same way instead of reporting "healthy"
		// from table existence alone.
		$tables_ok         = $migrator->all_tables_exist();
		$missing_indexes   = $migrator->missing_unique_indexes();
		$unique_indexes_ok = array() === $missing_indexes;

		$data = array(
			'ok'                     => $tables_ok && $unique_indexes_ok,
			'plugin_version'         => VAKANSSI_VERSION,
			'schema_version'         => vakanssi_option( Migrator::OPTION ),
			'schema_target'          => Schema::VERSION,
			'tables_ok'              => $tables_ok,
			'unique_indexes_ok'      => $unique_indexes_ok,
			'missing_unique_indexes' => $missing_indexes,
			'active_modules'         => $active,
			'storage'                => array(
				'guards_written'   => (bool) vakanssi_option( \Vakanssi\Security\ProtectedStorage::OPTION ),
				// Kept a strict bool: it is part of the published response
				// shape. The three-value answer is carried alongside it rather
				// than by widening this key's type.
				'http_verified'    => $storage->is_http_verified(),
				'http_state'       => $storage->verification_state(),
				'outside_web_root' => $storage->is_outside_web_root(),
			),
		);

		return new \WP_REST_Response( $data, 200 );
	}
}
