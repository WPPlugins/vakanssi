<?php
/**
 * Audit-log service.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Audit;

use Vakanssi\Database\Repositories\ActivityRepository;
use Vakanssi\Support\ClientIp;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Records security- and compliance-relevant actions to the activity table.
 *
 * Every sensitive operation (status change, CV download, erasure, …) should call
 * {@see log()} so the site has a defensible audit trail. Captures the acting user
 * and (filterable) client IP; the changes payload is JSON-encoded.
 */
class AuditLogger {

	/**
	 * Backing repository.
	 *
	 * @var ActivityRepository
	 */
	private $repository;

	/**
	 * Constructor.
	 *
	 * @param ActivityRepository|null $repository Optional repository (injectable for tests).
	 */
	public function __construct( ?ActivityRepository $repository = null ) {
		$this->repository = $repository ? $repository : new ActivityRepository();
	}

	/**
	 * Record an action.
	 *
	 * @param string               $entity_type Entity type, e.g. `application`, `candidate`, `file`.
	 * @param int                  $entity_id   Affected entity id.
	 * @param string               $action      Short action key, e.g. `status_changed`, `cv_downloaded`.
	 * @param array<string, mixed> $changes     Optional structured detail (old/new values, context).
	 * @return int Inserted row id (0 on failure).
	 */
	public function log( $entity_type, $entity_id, $action, array $changes = array() ) {
		$row = array(
			'entity_type' => sanitize_key( $entity_type ),
			'entity_id'   => (int) $entity_id,
			'user_id'     => get_current_user_id(),
			'action'      => sanitize_key( $action ),
			'changes'     => $changes ? wp_json_encode( $changes ) : null,
			'ip_address'  => $this->client_ip(),
		);

		/**
		 * Filter an audit row immediately before it is written.
		 *
		 * Lets sites redact or enrich audit data (e.g. anonymise IPs).
		 *
		 * @param array $row The row about to be inserted.
		 */
		$row = apply_filters( 'vakanssi/audit/row', $row );

		return $this->repository->insert( $row );
	}

	/**
	 * Recent activity for an entity (newest first).
	 *
	 * @param string $entity_type Entity type.
	 * @param int    $entity_id   Entity id.
	 * @param int    $limit       Maximum rows.
	 * @return array<int, array<string, mixed>>
	 */
	public function history( $entity_type, $entity_id, $limit = 50 ) {
		return $this->repository->for_entity( sanitize_key( $entity_type ), (int) $entity_id, $limit );
	}

	/**
	 * Resolve the client IP for the audit log.
	 *
	 * Privacy-first: the IP is ANONYMISED by default (last octet / low bits
	 * zeroed via {@see wp_privacy_anonymize_ip()}) so the log does not retain
	 * full visitor IPs. Sites with a documented lawful basis can opt into the
	 * full IP via the `vakanssi/audit/anonymize_ip` filter.
	 *
	 * @return string
	 */
	private function client_ip() {
		$ip = ClientIp::current();

		/**
		 * Whether to anonymise the stored IP. Defaults to true (GDPR-friendly).
		 *
		 * @param bool $anonymize Whether to anonymise.
		 */
		if ( '' !== $ip && apply_filters( 'vakanssi/audit/anonymize_ip', true ) && function_exists( 'wp_privacy_anonymize_ip' ) ) {
			$ip = wp_privacy_anonymize_ip( $ip );
		}

		/**
		 * Filter the (already anonymised) client IP stored in the audit log.
		 *
		 * Return an empty string to store no IP at all.
		 *
		 * @param string $ip The client IP after anonymisation.
		 */
		return (string) apply_filters( 'vakanssi/audit/ip', $ip );
	}
}
