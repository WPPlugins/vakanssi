<?php
/**
 * First-view tracking for applications.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Pipeline;

use Vakanssi\Database\Repositories\ApplicationMetaRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Records, team-wide, whether a human has ever opened an application — the
 * product definition of "viewed" is opening its candidate drawer. Stored as a
 * one-time `first_viewed_at` row in the application_meta table; "new" means
 * the row is absent. Two simultaneous first views could each insert a row;
 * that is benign (presence is what matters) and not worth a lock.
 */
class ViewTracker {

	/**
	 * Meta key holding the GMT timestamp of the first view.
	 */
	const META_KEY = 'first_viewed_at';

	/**
	 * @var ApplicationMetaRepository
	 */
	private $meta;

	/**
	 * Constructor.
	 *
	 * @param ApplicationMetaRepository|null $meta Meta repository.
	 */
	public function __construct( ?ApplicationMetaRepository $meta = null ) {
		$this->meta = $meta ? $meta : new ApplicationMetaRepository();
	}

	/**
	 * Whether anyone has viewed this application.
	 *
	 * @param int $application_id Application id.
	 * @return bool
	 */
	public function is_viewed( $application_id ) {
		$all = $this->meta->all_for( (int) $application_id );

		return isset( $all[ self::META_KEY ] );
	}

	/**
	 * Record the first view; a no-op on later views.
	 *
	 * @param int $application_id Application id.
	 * @return bool True when this call recorded the FIRST view.
	 */
	public function mark_viewed( $application_id ) {
		$application_id = (int) $application_id;
		if ( $this->is_viewed( $application_id ) ) {
			return false;
		}

		$this->meta->add( $application_id, self::META_KEY, gmdate( 'Y-m-d H:i:s' ) );

		/**
		 * Fires the FIRST time an application is viewed (its drawer opened).
		 *
		 * @param int $application_id Application id.
		 */
		do_action( 'vakanssi/application/viewed', $application_id );

		return true;
	}
}
