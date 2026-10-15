<?php
/**
 * Stage-event log maintenance.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Pipeline;

use Vakanssi\Database\Repositories\ApplicationRepository;
use Vakanssi\Database\Repositories\StageEventRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Purges an application's rows from the stage_events table when the
 * application is deleted, so no event outlives the record it describes.
 *
 * Registered unconditionally from Plugin::boot() (like Admin's menu-count
 * invalidators), so the purge runs on every request type.
 */
class StageEventLogger {

	/**
	 * @var StageEventRepository
	 */
	private $events;

	/**
	 * @var ApplicationRepository
	 */
	private $applications;

	/**
	 * Constructor.
	 *
	 * @param StageEventRepository|null  $events       Event repo.
	 * @param ApplicationRepository|null $applications Application repo.
	 */
	public function __construct( ?StageEventRepository $events = null, ?ApplicationRepository $applications = null ) {
		$this->events       = $events ? $events : new StageEventRepository();
		$this->applications = $applications ? $applications : new ApplicationRepository();
	}

	/**
	 * Wire the domain-event listeners.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'vakanssi/application/deleted', array( $this, 'on_deleted' ), 10, 2 );
	}

	/**
	 * Purge an application's events when it is deleted (privacy).
	 *
	 * @param int   $application_id Application id.
	 * @param array $application    The deleted row (unused; part of the signature).
	 * @return void
	 */
	public function on_deleted( $application_id, $application ) {
		unset( $application );
		$this->events->delete_for_application( (int) $application_id );
	}
}
