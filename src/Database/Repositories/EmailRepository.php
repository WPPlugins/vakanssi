<?php
/**
 * Email log repository.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Database\Repositories;

use Vakanssi\Database\Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Records every message the plugin sends, for deliverability tracking and to
 * prevent duplicate sends of the same templated message to the same application.
 */
class EmailRepository extends Repository {

	/**
	 * The `error` value {@see release_stale_sending()} stamps on a claim whose
	 * request died before it could report an outcome.
	 *
	 * Such a row is marked `failed` because it certainly did not COMPLETE, but
	 * that is not the same fact as "the host refused to send it": the request
	 * died between the claim and the update, and `wp_mail()` may well have
	 * handed the message over first. Nobody knows.
	 *
	 * Distinguishing the two matters because {@see count_failed_since()} feeds
	 * Site Health and the support report, which answer "is this site's mail
	 * working". One PHP fatal used to make both report a delivery problem and
	 * point the owner at an SMTP plugin they do not need, while burying any real
	 * failure in the same number.
	 *
	 * Deliberately a marker in `error` rather than a fourth `status` value:
	 * `status` is read by {@see already_sent()}, the drawer timeline and any
	 * customer query, and a new value there would have to be understood by all
	 * of them to mean what `failed` already means here.
	 */
	const ERROR_ABANDONED = 'send abandoned: the request ended before it reported an outcome';

	/**
	 * {@inheritDoc}
	 */
	protected function table() {
		return 'emails';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function formats() {
		return array(
			'application_id' => '%d',
			'template'       => '%s',
			'dedupe_key'     => '%s',
			'recipient'      => '%s',
			'subject'        => '%s',
			'status'         => '%s',
			'error'          => '%s',
			'sent_at'        => '%s',
			'created_at'     => '%s',
		);
	}

	/**
	 * Whether a templated message already sent successfully for an application.
	 *
	 * @param int    $application_id Application id.
	 * @param string $template       Template key.
	 * @return bool
	 */
	public function already_sent( $application_id, $template ) {
		global $wpdb;

		if ( $application_id <= 0 ) {
			return false;
		}

		$table = $this->full_table();

		$found = $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_emails; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare(
				"SELECT id FROM %i WHERE application_id = %d AND template = %s AND status = 'sent' LIMIT 1",
				array( $table, (int) $application_id, $template )
			)
		);

		return null !== $found;
	}

	/**
	 * Insert a claim row (the `status = 'sending'` + `dedupe_key` row a
	 * claim-first send writes before attempting delivery).
	 *
	 * Identical to {@see insert_if_application_exists()} except that losing the
	 * UNIQUE-key race — another request already holds this dedupe_key — is an
	 * expected, handled outcome here, not a bug: the resulting wpdb error is
	 * suppressed so a routine concurrent duplicate doesn't spam the site's
	 * error log. The caller still gets the normal signal (0 = lost the race /
	 * insert failed).
	 *
	 * It goes through the guarded insert, not the plain one, because this is
	 * the highest-volume writer of the log: every confirmation, rejection and
	 * stage email claims here. An unguarded claim racing an application delete
	 * left a row carrying the candidate's name and address behind, reachable by
	 * neither GDPR erasure nor the retention purge — both of which walk live
	 * applications. The caller needs no change: it already treats 0 as "do not
	 * send", which is exactly the right answer for an application that no
	 * longer exists.
	 *
	 * @param array<string, mixed> $data Column => value pairs (see {@see insert()}).
	 * @return int New row id, or 0 if the claim lost the race, the application
	 *             is gone, or the insert failed.
	 */
	public function claim( array $data ) {
		global $wpdb;

		$was_suppressed = $wpdb->suppress_errors( true );
		$id             = $this->insert_if_application_exists( $data );
		$wpdb->suppress_errors( $was_suppressed );

		return $id;
	}

	/**
	 * Insert a log row only while its application still exists.
	 *
	 * An email log row carries the candidate's address and the subject line, so
	 * one left behind by a deleted application is candidate PII that neither
	 * GDPR erasure nor the retention purge can reach again — both are keyed on
	 * a live application. Measured live: an ad-hoc message sent while an admin
	 * deleted the same application left exactly that row behind in 15 of 15
	 * runs, because the send path checked the application existed and the
	 * cascade ran between that check and this insert.
	 *
	 * Application-less sends (`application_id` 0, e.g. a site-level alert) have no
	 * parent to check and are inserted unconditionally.
	 *
	 * @param array<string, mixed> $data Column => value pairs.
	 * @return int New row id, or 0 when the application no longer exists (or on failure).
	 */
	public function insert_if_application_exists( array $data ) {
		global $wpdb;

		$application_id = isset( $data['application_id'] ) ? (int) $data['application_id'] : 0;

		if ( $application_id <= 0 ) {
			return (int) $this->insert( $data );
		}

		list( $data ) = $this->filter_writable( $this->stamp_timestamps( $data, true ) );

		$table  = $this->full_table();
		$parent = vakanssi_table( 'applications' );

		/*
		 * One statement writes every column, so each column says what a key
		 * the caller left out, or set to null, becomes. It must be exactly
		 * what the table would have stored had the column been left out of
		 * the INSERT, because that is what the callers rely on:
		 *
		 * - The nullable columns (dedupe_key, subject, error, sent_at) store
		 *   SQL NULL for a missing or null value. A NULL cannot travel through
		 *   a placeholder: $wpdb->prepare() binds PHP null to %s as the empty
		 *   string, so `dedupe_key => null` would be written as '' and collide
		 *   on the UNIQUE index with every other resend, and a null `sent_at`
		 *   would become a zero date. So each one is `IF( %d, NULL, %s )`: the
		 *   flag is 1 for a missing or null value and the column gets a real
		 *   NULL, otherwise the value is bound as usual. An empty subject is a
		 *   value, not a missing one, and stays ''.
		 * - The NOT NULL text columns (template, recipient, status) default to
		 *   the empty string, which is also what a null becomes.
		 * - created_at is always stamped above.
		 *
		 * EmailGuardedInsertValuesTest pins each case against the table.
		 */
		$nullable = static function ( $column ) use ( $data ) {
			return isset( $data[ $column ] ) ? array( 0, $data[ $column ] ) : array( 1, '' );
		};
		$text     = static function ( $column ) use ( $data ) {
			return isset( $data[ $column ] ) ? $data[ $column ] : '';
		};

		list( $dedupe_null, $dedupe_key ) = $nullable( 'dedupe_key' );
		list( $subject_null, $subject )   = $nullable( 'subject' );
		list( $error_null, $error )       = $nullable( 'error' );
		list( $sent_null, $sent_at )      = $nullable( 'sent_at' );

		$was_suppressed = $wpdb->suppress_errors( true );

		$affected = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_emails (written) and vakanssi_applications (existence check in the same statement); no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
			$wpdb->prepare(
				'INSERT INTO %i ( application_id, template, dedupe_key, recipient, subject, status, error, sent_at, created_at )
				SELECT %d, %s, IF( %d, NULL, %s ), %s, IF( %d, NULL, %s ), %s, IF( %d, NULL, %s ), IF( %d, NULL, %s ), %s FROM DUAL
				WHERE EXISTS ( SELECT 1 FROM %i WHERE id = %d )',
				array(
					$table,
					$application_id,
					$text( 'template' ),
					$dedupe_null,
					$dedupe_key,
					$text( 'recipient' ),
					$subject_null,
					$subject,
					$text( 'status' ),
					$error_null,
					$error,
					$sent_null,
					$sent_at,
					$data['created_at'],
					$parent,
					$application_id,
				)
			)
		);

		$wpdb->suppress_errors( $was_suppressed );

		return $affected ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Self-heal a claim orphaned by a crashed request.
	 *
	 * `Mailer::send()` INSERTs a `status = 'sending'` row (with a deterministic
	 * dedupe_key) BEFORE calling `wp_mail()`, then updates it to `sent`/`failed`
	 * once the send completes. If the request dies in between (PHP fatal, OOM,
	 * server kill) that row is stuck `sending` forever — since the UNIQUE index
	 * has no notion of "abandoned", it would otherwise block every future send
	 * for that (application, template) pair. Called with the key a new send is
	 * about to claim, this frees any row still `sending` after $seconds (longer
	 * than any real `wp_mail()` call takes) so the new send can proceed instead
	 * of being blocked by a corpse.
	 *
	 * The released row is stamped {@see ERROR_ABANDONED} rather than left with a
	 * NULL error, so the health checks can tell a request that died from a host
	 * that refused to send.
	 *
	 * @param string $dedupe_key Dedupe key to release.
	 * @param int    $seconds    Age threshold in seconds. Default 300.
	 * @return int|false Rows affected, or false on error.
	 */
	public function release_stale_sending( $dedupe_key, $seconds = 300 ) {
		global $wpdb;

		$table  = $this->full_table();
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - (int) $seconds );

		return $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_emails; no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
			$wpdb->prepare(
				"UPDATE %i SET status = 'failed', error = %s, dedupe_key = NULL WHERE dedupe_key = %s AND status = 'sending' AND created_at < %s",
				array( $table, self::ERROR_ABANDONED, $dedupe_key, $cutoff )
			)
		);
	}

	/**
	 * All logged email rows for an application, newest first.
	 *
	 * @param int $application_id Application id.
	 * @return array<int, array<string, mixed>>
	 */
	public function for_application( $application_id ) {
		global $wpdb;

		$table = $this->full_table();

		return $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_emails; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare(
				'SELECT * FROM %i WHERE application_id = %d ORDER BY id DESC',
				array( $table, (int) $application_id )
			),
			ARRAY_A
		);
	}

	/**
	 * Logged sends for several applications at once, keyed by application id.
	 *
	 * The batched twin of {@see for_application()} — same columns, same order
	 * within each group. Applications with no sends are absent from the map.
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

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_emails; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare(
				'SELECT * FROM %i WHERE application_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY application_id ASC, id DESC',
				array_merge( array( $this->full_table() ), $ids )
			),
			ARRAY_A
		);

		return $this->group_by_application( (array) $rows );
	}

	/**
	 * Count sends the mail transport actually refused, on/after a GMT datetime.
	 *
	 * Excludes claims released by {@see release_stale_sending()}: those are
	 * marked `failed` but carry {@see ERROR_ABANDONED}, and counting them here
	 * told a site whose PHP had fatalled once that its mail transport was
	 * broken. {@see count_abandoned_since()} reports those separately.
	 *
	 * @param string $since MySQL datetime (GMT).
	 * @return int
	 */
	public function count_failed_since( $since ) {
		global $wpdb;

		$table = $this->full_table();

		$count = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_emails; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE status = 'failed' AND created_at >= %s AND ( error IS NULL OR error <> %s )",
				array( $table, $since, self::ERROR_ABANDONED )
			)
		);

		return $count;
	}

	/**
	 * Count successful sends on/after a GMT datetime.
	 *
	 * The denominator for {@see count_failed_since()}. Without it "no failures"
	 * is indistinguishable from "nothing was sent", and Site Health reported a
	 * site that had never sent an email as one whose email was working.
	 *
	 * Rows of sample applications are not counted. Sample content records the
	 * emails a real application would have produced without mailing anything
	 * ({@see \Vakanssi\Modules\Email\Notifications::log_sample_send()}), so
	 * counting them would hand a fresh install that has never sent a message
	 * the same green tick this denominator exists to withhold.
	 *
	 * @param string $since MySQL datetime (GMT).
	 * @return int
	 */
	public function count_sent_since( $since ) {
		global $wpdb;

		$table = $this->full_table();

		$count = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_emails and vakanssi_application_meta; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i e WHERE e.status = 'sent' AND e.created_at >= %s AND NOT EXISTS ( SELECT 1 FROM %i m WHERE m.application_id = e.application_id AND m.meta_key = %s )",
				array( $table, $since, vakanssi_table( 'application_meta' ), \Vakanssi\Admin\SampleContent::APP_FLAG )
			)
		);

		return $count;
	}

	/**
	 * Count claims abandoned by a request that died mid-send, on/after a GMT
	 * datetime. The other half of {@see count_failed_since()}.
	 *
	 * Both shapes: a claim {@see release_stale_sending()} already stamped, and
	 * one still `sending` after five minutes because the same message was
	 * never tried again, which is the only thing that releases it.
	 *
	 * @param string $since MySQL datetime (GMT).
	 * @return int
	 */
	public function count_abandoned_since( $since ) {
		global $wpdb;

		$table = $this->full_table();

		$count = (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_emails; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE created_at >= %s AND ( ( status = 'failed' AND error = %s ) OR ( status = 'sending' AND created_at < %s ) )",
				array( $table, $since, self::ERROR_ABANDONED, self::stuck_cutoff() )
			)
		);

		return $count;
	}

	/**
	 * The newest sends on/after a GMT datetime that did not go out, each with
	 * the candidate's name when the row belongs to an application that still
	 * exists.
	 *
	 * "Did not go out" is a `failed` row (refused by the transport, or stamped
	 * {@see ERROR_ABANDONED}), or a `sending` claim older than five minutes:
	 * the request died mid-send and nothing came back to release it, which
	 * {@see release_stale_sending()} only does when the same message is tried
	 * again.
	 *
	 * Nothing is left out for having "gone out later". The log keeps no body,
	 * so no later row can prove it was the same message (two interviews for
	 * one job share a subject; `custom` and `automation` are one label for
	 * many messages). `sent_later` reports the one fact the log can prove: a
	 * later email with the same subject reached the same address for the same
	 * application. The owner decides what that means.
	 *
	 * One query, so listing them costs the same at 20 rows as at 1. The name
	 * columns come back empty for a send with no application (the scoping
	 * lapse alert) or whose application was deleted; `application_exists`
	 * tells those apart from a nameless candidate.
	 *
	 * @param string $since MySQL datetime (GMT).
	 * @param int    $limit Most rows to return.
	 * @return array<int, array<string, string>>
	 */
	public function recent_failures( $since, $limit = 20 ) {
		global $wpdb;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_emails, vakanssi_applications, vakanssi_candidates; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare(
				"SELECT e.id, e.application_id, e.template, e.recipient, e.subject, e.status, e.error, e.created_at,
					IF( a.id IS NULL, 0, 1 ) AS application_exists, c.first_name, c.last_name,
					EXISTS (
						SELECT 1 FROM %i s
						WHERE s.recipient = e.recipient AND s.subject <=> e.subject
							AND s.application_id = e.application_id AND s.status = 'sent' AND s.id > e.id
					) AS sent_later
				FROM %i e
				LEFT JOIN %i a ON a.id = e.application_id AND e.application_id > 0
				LEFT JOIN %i c ON c.id = a.candidate_id
				WHERE e.created_at >= %s
					AND ( e.status = 'failed' OR ( e.status = 'sending' AND e.created_at < %s ) )
				ORDER BY e.created_at DESC, e.id DESC
				LIMIT %d",
				array( $this->full_table(), $this->full_table(), vakanssi_table( 'applications' ), vakanssi_table( 'candidates' ), $since, self::stuck_cutoff(), max( 1, (int) $limit ) )
			),
			ARRAY_A
		);

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * How many rows {@see recent_failures()} would return with no limit: the
	 * same set Site Health counts, {@see count_failed_since()} plus
	 * {@see count_abandoned_since()}.
	 *
	 * @param string $since MySQL datetime (GMT).
	 * @return int
	 */
	public function count_recent_failures( $since ) {
		global $wpdb;

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_emails; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i e
				WHERE e.created_at >= %s
					AND ( e.status = 'failed' OR ( e.status = 'sending' AND e.created_at < %s ) )",
				array( $this->full_table(), $since, self::stuck_cutoff() )
			)
		);
	}

	/**
	 * A `sending` claim older than this (GMT) belongs to a request that died:
	 * the same five minutes {@see release_stale_sending()} waits.
	 *
	 * @return string
	 */
	private static function stuck_cutoff() {
		return gmdate( 'Y-m-d H:i:s', time() - 300 );
	}
}
