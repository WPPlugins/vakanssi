<?php
/**
 * Interview repository.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Database\Repositories;

use Vakanssi\Database\Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Persists scheduled interviews to the `vakanssi_interviews` table (one row per
 * interview). Used by the Interviews module ({@see \Vakanssi\Modules\Interviews\InterviewService}).
 */
class InterviewRepository extends Repository {

	/**
	 * {@inheritDoc}
	 */
	protected function table() {
		return 'interviews';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function formats() {
		return array(
			'application_id'  => '%d',
			'candidate_id'    => '%d',
			'job_title'       => '%s',
			'organizer_id'    => '%d',
			'interviewers'    => '%s',
			'title'           => '%s',
			'stage_id'        => '%d',
			'mode'            => '%s',
			'location'        => '%s',
			'status'          => '%s',
			'scheduled_at'    => '%s',
			'duration'        => '%d',
			'slots'           => '%s',
			'token'           => '%s',
			'candidate_name'  => '%s',
			'candidate_email' => '%s',
			'ics_uid'         => '%s',
			'sequence'        => '%d',
			'notes'           => '%s',
			'created_at'      => '%s',
			'updated_at'      => '%s',
		);
	}

	/**
	 * All interviews for an application, soonest scheduled first (unscheduled last).
	 *
	 * @param int $application_id Application id.
	 * @return array<int, array<string, mixed>>
	 */
	public function for_application( $application_id ) {
		global $wpdb;

		$table = $this->full_table();

		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_interviews; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare( 'SELECT * FROM %i WHERE application_id = %d ORDER BY scheduled_at IS NULL, scheduled_at ASC, id DESC', array( $table, (int) $application_id ) ),
			ARRAY_A
		);
	}

	/**
	 * Interviews for several applications at once, keyed by application id.
	 *
	 * The batched twin of {@see for_application()} — same columns, same order
	 * within each group. Applications with no interviews are absent from the map.
	 *
	 * @param array<int, mixed> $application_ids Application ids.
	 * @return array<int, array<int, array<string, mixed>>>
	 */
	public function for_applications( array $application_ids ) {
		global $wpdb;

		$ids = $this->batch_ids( $application_ids );
		if ( array() === $ids ) {
			return array();
		}

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_interviews; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare(
				'SELECT * FROM %i WHERE application_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY application_id ASC, scheduled_at IS NULL, scheduled_at ASC, id DESC',
				array_merge( array( $this->full_table() ), $ids )
			),
			ARRAY_A
		);

		return $this->group_by_application( (array) $rows );
	}

	/**
	 * Atomically cancel an interview — the CAS every cancel() call goes
	 * through, so two nearly-simultaneous cancels (a doubled click, a
	 * retried request) cannot both perform the transition: the conditional
	 * UPDATE only matches while the row is in a cancellable status, and
	 * `sequence` bumps in the same statement (never a PHP-side read+1) so a
	 * concurrent writer can't clobber another's bump. Returns the number of
	 * rows actually changed: `1` for the request that performed the
	 * transition, `0` for any that lost the race or found the row already
	 * canceled or completed. The caller re-finds the row on success to get
	 * the accurate bumped sequence for the outgoing CANCEL calendar message.
	 *
	 * ## The cancellable statuses
	 *
	 * Anything but the two terminal states, written into each UPDATE below:
	 * not `canceled` (already done) and not `completed`. A completed interview
	 * took place, and canceling it rewrote that history and mailed the
	 * candidate a calendar CANCEL for a meeting they had attended (#15). Every
	 * other status is still ahead and can be called off.
	 *
	 * @param int         $id              Interview id.
	 * @param string|null $expected_status Optional status the row must also be in.
	 * @return int Rows affected (1 = canceled by this call, 0 = nothing changed).
	 */
	public function cancel_if_not_canceled( $id, $expected_status = null ) {
		global $wpdb;

		$table    = $this->full_table();
		$expected = null !== $expected_status && '' !== $expected_status;

		// Both branches carry the terminal states IN the predicate, so the database
		// decides, not a PHP read taken before the write. The old predicate,
		// `status <> 'canceled'`, also matched a COMPLETED interview: with no
		// precondition it canceled one outright, and with
		// `expected_status=completed` it did the same.
		//
		// The caller's precondition belongs IN the predicate too, not in a PHP
		// comparison before it: a cancel racing a complete used to find the row
		// already completed and cancel it anyway (measured: 12 of 20
		// collisions). Binding `expected_status` here makes the database
		// arbitrate, the same way ApplicationDetailsService::claim_details_version()
		// had to stop comparing in PHP.

		if ( $expected ) {
			return (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_interviews; no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
				$wpdb->prepare( "UPDATE %i SET status = 'canceled', sequence = sequence + 1, updated_at = %s WHERE id = %d AND status NOT IN ('canceled', 'completed') AND status = %s", array( $table, current_time( 'mysql', true ), (int) $id, (string) $expected_status ) )
			);
		}

		return (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_interviews; no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
			$wpdb->prepare( "UPDATE %i SET status = 'canceled', sequence = sequence + 1, updated_at = %s WHERE id = %d AND status NOT IN ('canceled', 'completed')", array( $table, current_time( 'mysql', true ), (int) $id ) )
		);
	}

	/**
	 * Atomically mark a `scheduled` interview `completed`. Only matches while
	 * the row is still `scheduled`, so a request racing a cancel/reschedule
	 * for the same interview cannot complete a row that just moved out from
	 * under it. No SEQUENCE bump: completion sends no calendar message.
	 *
	 * @param int $id Interview id.
	 * @return int Rows affected (1 = completed, 0 = was not scheduled).
	 */
	public function complete_scheduled( $id ) {
		global $wpdb;

		$table = $this->full_table();

		$affected = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_interviews; no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
			$wpdb->prepare( "UPDATE %i SET status = 'completed', updated_at = %s WHERE id = %d AND status = 'scheduled'", array( $table, current_time( 'mysql', true ), (int) $id ) )
		);

		return (int) $affected;
	}

	/**
	 * Atomically move a `scheduled` interview to a new time, bumping SEQUENCE
	 * in the same statement. Only matches while the row is still `scheduled`.
	 *
	 * @param int    $id           Interview id.
	 * @param string $scheduled_at New start (GMT `Y-m-d H:i:s`).
	 * @return int Rows affected (1 = rescheduled, 0 = was not scheduled).
	 */
	public function reschedule_scheduled( $id, $scheduled_at ) {
		global $wpdb;

		$table = $this->full_table();

		$affected = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_interviews; no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
			$wpdb->prepare( "UPDATE %i SET scheduled_at = %s, sequence = sequence + 1, updated_at = %s WHERE id = %d AND status = 'scheduled'", array( $table, (string) $scheduled_at, current_time( 'mysql', true ), (int) $id ) )
		);

		return (int) $affected;
	}

	/**
	 * Atomically edit an interview's details (everything but the time — see
	 * {@see reschedule_scheduled()}), bumping SEQUENCE in the same statement.
	 *
	 * `$required_status` is bound INTO the predicate rather than compared in
	 * PHP first, so a row that moves out from under this caller between the read
	 * and the write does not get edited anyway. For a `scheduled` row the
	 * attendees hold a calendar entry, so the caller re-sends the invite and the
	 * bumped SEQUENCE makes their clients update it in place.
	 *
	 * `$expected_interviewers`, when given, is bound the same way: the caller
	 * mails a cancellation to everyone it is removing, worked out from the
	 * list it READ, so the write must still find that list. Otherwise an edit
	 * racing another edit that added someone would drop them without telling
	 * them (#16).
	 *
	 * @param int         $id                    Interview id.
	 * @param string      $title                 Title.
	 * @param string      $mode                  Mode (video/phone/onsite).
	 * @param string      $location              Location.
	 * @param int         $duration              Duration in minutes.
	 * @param string      $interviewers          JSON-encoded array of interviewer user ids.
	 * @param string      $notes                 Internal notes (staff calendar document only).
	 * @param string      $required_status       Status the row must still be in. Default `scheduled`.
	 * @param string|null $expected_interviewers Stored `interviewers` value the row must still hold
	 *                                           (NULL in the column matches ''). Null = not checked.
	 * @return int Rows affected (1 = updated, 0 = the row was in another status or list).
	 */
	public function update_details_scheduled( $id, $title, $mode, $location, $duration, $interviewers, $notes = '', $required_status = 'scheduled', $expected_interviewers = null ) {
		global $wpdb;

		$table = $this->full_table();

		if ( null !== $expected_interviewers ) {
			$affected = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_interviews; no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
				$wpdb->prepare( "UPDATE %i SET title = %s, mode = %s, location = %s, duration = %d, interviewers = %s, notes = %s, sequence = sequence + 1, updated_at = %s WHERE id = %d AND status = %s AND COALESCE(interviewers, '') = %s", array( $table, (string) $title, (string) $mode, (string) $location, (int) $duration, (string) $interviewers, (string) $notes, current_time( 'mysql', true ), (int) $id, (string) $required_status, (string) $expected_interviewers ) )
			);

			return (int) $affected;
		}

		$affected = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_interviews; no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
			$wpdb->prepare( 'UPDATE %i SET title = %s, mode = %s, location = %s, duration = %d, interviewers = %s, notes = %s, sequence = sequence + 1, updated_at = %s WHERE id = %d AND status = %s', array( $table, (string) $title, (string) $mode, (string) $location, (int) $duration, (string) $interviewers, (string) $notes, current_time( 'mysql', true ), (int) $id, (string) $required_status ) )
		);

		return (int) $affected;
	}

	/**
	 * Find a just-created `scheduled` interview for the same application and
	 * start time, created within the last `$window` seconds — the
	 * idempotency check `schedule()` uses (under a named lock) so a doubled
	 * create (double-submit, retried request) returns the existing interview
	 * instead of inserting — and inviting — a duplicate.
	 *
	 * @param int    $application_id Application id.
	 * @param string $scheduled_at   Start (GMT `Y-m-d H:i:s`).
	 * @param int    $window         Lookback window in seconds. Default 120.
	 * @return array<string, mixed>|null
	 */
	public function find_recent_duplicate( $application_id, $scheduled_at, $window = 120 ) {
		global $wpdb;

		$table  = $this->full_table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - (int) $window );

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_interviews; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare(
				"SELECT * FROM %i WHERE application_id = %d AND scheduled_at = %s AND status = 'scheduled' AND created_at >= %s ORDER BY id DESC LIMIT 1",
				array( $table, (int) $application_id, (string) $scheduled_at, $cutoff )
			),
			ARRAY_A
		);

		return $row ? $row : null;
	}

	/**
	 * Upcoming scheduled interviews (from now), soonest first.
	 *
	 * ## The status vocabulary this reader accepts
	 *
	 * `scheduled` and nothing else. The column's producible vocabulary is
	 * a closed set of status words: nothing writes it but a hardcoded literal,
	 * at insert ({@see \Vakanssi\Modules\Interviews\InterviewService::schedule()})
	 * and in the compare-and-swap updates in this class; no REST parameter, hook,
	 * importer or migration can put a caller-supplied string there.
	 *
	 * This predicate and {@see count_between()} used to read
	 * `status IN ('scheduled','confirmed')`. `confirmed` is not in that
	 * vocabulary and never has been: it came from the plan document that
	 * specified these two methods, which asserted the state machine instead of
	 * deriving it. The arm could not match, so removing it changes no result
	 * that any writer here can produce. It is removed rather than kept because
	 * the repo's most expensive bug class is a reader and a writer disagreeing
	 * about what a column means, and a predicate that documents a fifth state
	 * is an invitation to add a writer for it on one side only. A foreign value
	 * arriving from outside the plugin is now excluded, which is the honest
	 * answer: an interview in a state this plugin cannot reach is not one it
	 * should be telling a recruiter to expect.
	 *
	 * ## The applications join
	 *
	 * The query joins the applications table as `a`. The join is INNER on
	 * purpose: an interview with no application behind it is not a row this
	 * plugin can produce. Every code path that inserts one refuses an
	 * `application_id` of zero or less, and {@see \Vakanssi\Modules\Pipeline\ApplicationService::delete()}
	 * cascades through {@see \Vakanssi\Modules\Privacy\PersonalDataCategories::application_tables()},
	 * which includes `interviews`, so a deleted application takes its
	 * interviews with it. `SELECT i.*` keeps the row shape callers already read
	 * (`title`, `candidate_name`, `application_id`, `scheduled_at`); the join is
	 * a gate, not a source of columns.
	 *
	 * @param string $now_gmt GMT datetime lower bound (`Y-m-d H:i:s`).
	 * @param int    $limit   Max rows.
	 * @return array<int, array<string, mixed>>
	 */
	public function upcoming( $now_gmt, $limit = 20 ) {
		global $wpdb;

		$table = $this->full_table();
		$apps  = vakanssi_table( 'applications' );

		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_interviews and vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare(
				"SELECT i.* FROM %i i INNER JOIN %i a ON a.id = i.application_id WHERE i.scheduled_at >= %s AND i.status = 'scheduled' ORDER BY i.scheduled_at ASC LIMIT %d",
				$table,
				$apps,
				(string) $now_gmt,
				(int) $limit
			),
			ARRAY_A
		);
	}

	/**
	 * Count `scheduled` interviews with a start time in a GMT window.
	 *
	 * Same predicate, the same reasoning about the phantom `confirmed` state
	 * and the same applications join as {@see upcoming()}. This one feeds the
	 * "Interviews next 7 days" tile, which sits directly above the card
	 * `upcoming()` fills, so the two count the same rows.
	 *
	 * @param string $from_gmt Inclusive lower bound (MySQL GMT datetime).
	 * @param string $to_gmt   Inclusive upper bound (MySQL GMT datetime).
	 * @return int
	 */
	public function count_between( $from_gmt, $to_gmt ) {
		global $wpdb;

		$table = $this->full_table();
		$apps  = vakanssi_table( 'applications' );

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_interviews and vakanssi_applications; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i i INNER JOIN %i a ON a.id = i.application_id WHERE i.scheduled_at >= %s AND i.scheduled_at <= %s AND i.status = 'scheduled'",
				$table,
				$apps,
				(string) $from_gmt,
				(string) $to_gmt
			)
		);
	}
}
