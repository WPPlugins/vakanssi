<?php
/**
 * Notes service: add + read body-only notes on a candidate.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Notes;

use Vakanssi\Database\Repositories\NoteRepository;
use Vakanssi\Audit\AuditLogger;
use Vakanssi\Support\VisibleText;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Persists and reads private notes. A note's `mentions` list is whatever the
 * `vakanssi/notes/resolve_mentions` filter returns, which is an empty list
 * unless an add-on resolves the ids the client sent.
 */
final class NotesService {

	/** @var NoteRepository */
	private $notes;

	/** @var AuditLogger|null */
	private $audit;

	/**
	 * @param NoteRepository|null $notes Note repository.
	 * @param AuditLogger|null    $audit Audit logger.
	 */
	public function __construct( ?NoteRepository $notes = null, ?AuditLogger $audit = null ) {
		$this->notes = $notes ? $notes : new NoteRepository();
		$this->audit = $audit;
	}

	/**
	 * Post a private note.
	 *
	 * @param int    $application_id Application id.
	 * @param int    $author_id      Author user id.
	 * @param string $body           Note body.
	 * @param array  $raw_mentions   Raw client mention ids, passed to the resolve filter.
	 * @return int|\WP_Error New note id, or error.
	 */
	public function post_note( $application_id, $author_id, $body, $raw_mentions = array() ) {
		$body = trim( (string) $body );
		// A value with no visible character counts as blank, see VisibleText.
		if ( ! VisibleText::has_visible( $body ) ) {
			return new \WP_Error( 'vakanssi_empty_note', __( 'The note is empty.', 'vakanssi' ) );
		}

		// The application must exist, and must still exist when the row lands.
		// This path had NO existence check at all: a POST to
		// `/applications/999999/notes` answered 200 and wrote a note about a
		// candidate, keyed to nothing. Under a real race that is worse than
		// untidy — a note posted while an admin deleted the application
		// survived the cascade in every measured run, leaving free text about a
		// real person where neither GDPR erasure nor the retention purge (both
		// keyed on a live application) can ever reach it again.
		//
		// The locking read inside a transaction is what makes it hold: the
		// delete claims the same row before cascading, so the two serialise —
		// either this note commits first and the cascade sweeps it, or the
		// delete commits first and this read finds nothing. `find_live_for_update`
		// rather than `find_for_update` because the retention purge ANONYMISES in
		// place rather than deleting: without the `anonymized_at IS NULL` half, a
		// note that merely waited for the purge to finish would then be written
		// onto a record already stamped as holding no live personal data.
		$tx = new \Vakanssi\Support\Transaction( 'post_note' );

		if ( ! ( new \Vakanssi\Database\Repositories\ApplicationRepository() )->find_live_for_update( (int) $application_id ) ) {
			$tx->rollback();

			return new \WP_Error( 'vakanssi_not_found', __( 'Application not found.', 'vakanssi' ), array( 'status' => 404 ) );
		}

		/**
		 * Resolve raw client mention ids to a validated id list. The default is
		 * an empty list.
		 *
		 * @param int[] $resolved       Validated mention ids (default empty).
		 * @param array $raw_mentions   Raw ids from the client.
		 * @param int   $application_id Application id.
		 */
		$mentions = (array) apply_filters( 'vakanssi/notes/resolve_mentions', array(), (array) $raw_mentions, (int) $application_id );

		$note_id = (int) $this->notes->insert(
			array(
				'application_id' => (int) $application_id,
				'user_id'        => (int) $author_id,
				'body'           => $body,
				'mentions'       => (string) wp_json_encode( array_values( $mentions ) ),
			)
		);

		if ( $note_id <= 0 ) {
			$tx->rollback();

			return new \WP_Error( 'vakanssi_db', __( 'Could not save the note.', 'vakanssi' ) );
		}

		$tx->commit();

		if ( $this->audit ) {
			$this->audit->log( 'note', $note_id, 'note_added', array( 'application_id' => (int) $application_id ) );
		}

		/**
		 * Fires after a private note is stored. The body is passed so a listener
		 * does not need to re-read the row.
		 *
		 * @param int    $note_id        New note id.
		 * @param int    $application_id Application id.
		 * @param int[]  $mentions       Validated mentioned user ids (empty by default).
		 * @param string $body           The note body.
		 */
		do_action( 'vakanssi/note/added', $note_id, (int) $application_id, array_values( $mentions ), $body );

		return $note_id;
	}

	/**
	 * Edit a note's body. Author-only (you may only edit your own words); the
	 * note must belong to the given application (IDOR guard).
	 *
	 * @param int         $application_id Application the note must belong to.
	 * @param int         $note_id        Note id.
	 * @param int         $user_id        Current user id.
	 * @param string      $body           New body.
	 * @param array|null  $raw_mentions   Raw client mention ids, passed to the resolve filter; null
	 *                                   keeps the stored mentions unchanged — the client
	 *                                   sent no mention list at all.
	 * @param string|null $expected_body Optimistic-concurrency precondition: the body the
	 *                                   editor loaded. Null = legacy last-write-wins.
	 * @return array|\WP_Error The refreshed payload, or an error.
	 */
	public function update_note( $application_id, $note_id, $user_id, $body, $raw_mentions = null, $expected_body = null ) {
		$note_id = (int) $note_id;
		$note    = $this->notes->find( $note_id );
		if ( ! $note || (int) $note['application_id'] !== (int) $application_id ) {
			return new \WP_Error( 'vakanssi_not_found', __( 'Note not found.', 'vakanssi' ), array( 'status' => 404 ) );
		}
		if ( (int) $note['user_id'] !== (int) $user_id ) {
			return new \WP_Error( 'vakanssi_forbidden', __( 'You can only edit your own notes.', 'vakanssi' ), array( 'status' => rest_authorization_required_code() ) );
		}

		$body = trim( (string) $body );
		// A body with no visible character is empty, unless it is the body the
		// note already has (stored before 1.2.3): a save that changes only the
		// mentions must not be refused.
		if ( '' === $body || ( ! VisibleText::has_visible( $body ) && trim( (string) $note['body'] ) !== $body ) ) {
			return new \WP_Error( 'vakanssi_empty_note', __( 'The note is empty.', 'vakanssi' ), array( 'status' => 400 ) );
		}

		// Who was already on the note, read before the write. The difference against
		// the stored list afterwards is what the notification listener acts on, so
		// an edit re-mails only the teammates it actually added.
		$old = array_map( 'intval', (array) json_decode( (string) $note['mentions'], true ) );

		if ( null === $raw_mentions ) {
			// Client sent no mention list (older API clients, and any body-only save):
			// keep exactly what is stored rather than resolving [] and wiping them.
			$mentions_json = (string) $note['mentions'];
			if ( '' === $mentions_json ) {
				$mentions_json = '[]';
			}
		} else {
			$resolved = array_map( 'intval', (array) apply_filters( 'vakanssi/notes/resolve_mentions', array(), (array) $raw_mentions, (int) $application_id ) );

			// An edit must never erase a mention the editor could not see. A client
			// can only offer the teammates the resolver still accepts HERE, so a
			// teammate who has left, or who can no longer see this application, is
			// missing from the client's list because it was never offered one --
			// not because anyone removed it. Resolving the client list
			// alone would rewrite the note's record of who was named, so a typo fix
			// months later would quietly delete history nobody asked to delete.
			//
			// Re-resolving the STORED ids through the same filter says which of them
			// the client could have controlled; whatever it drops is carried across
			// untouched. The client stays in charge of everyone it can actually see,
			// including removing them.
			//
			// Only when a resolver is actually registered: with none, the filter
			// returns the empty default, which would make every stored id look
			// unseen and freeze the list permanently.
			if ( has_filter( 'vakanssi/notes/resolve_mentions' ) ) {
				$still_offered = array_map( 'intval', (array) apply_filters( 'vakanssi/notes/resolve_mentions', array(), $old, (int) $application_id ) );
				$unseen        = array_diff( $old, $still_offered );
				$resolved      = array_unique( array_merge( $resolved, $unseen ) );
			}

			$mentions_json = (string) wp_json_encode( array_values( $resolved ) );
		}

		// Optimistic-concurrency precondition. Absent means legacy last-write-wins,
		// so existing callers (and the note thread) are unaffected. Present —
		// the body the editor loaded — guards against the same author overwriting
		// their own newer edit from a second tab (cross-author edits are already
		// blocked above). No stored version column is needed: the body IS its own
		// precondition, exactly like `expected_rating`.
		if ( null !== $expected_body ) {
			$expected_body = trim( (string) $expected_body );

			if ( 1 !== $this->notes->claim_body_update( $note_id, $body, $mentions_json, $expected_body ) ) {
				// 0 rows affected is ambiguous: either the stored body has moved away
				// from the caller's base (a real conflict) OR the new body equals the
				// stored body, which MySQL reports as 0 affected even though the
				// precondition held (re-saving unchanged text). Re-read to tell them
				// apart — same disambiguation the rating claim makes.
				$fresh = $this->notes->find( $note_id );
				if ( ! $fresh || trim( (string) $fresh['body'] ) !== $expected_body ) {
					return new \WP_Error(
						'vakanssi_conflict',
						__( 'This note was changed somewhere else while you were editing. Review the current text and try again.', 'vakanssi' ),
						array( 'status' => 409 )
					);
				}

				// Base is still current; only the (identical) body did not change a
				// row. Persist any mention change so the two paths converge.
				$this->notes->update( $note_id, array( 'mentions' => $mentions_json ) );
			}
		} elseif ( false === $this->notes->update(
			$note_id,
			array(
				'body'     => $body,
				'mentions' => $mentions_json,
			)
		) ) {
			return new \WP_Error( 'vakanssi_db', __( 'Could not save the note.', 'vakanssi' ), array( 'status' => 500 ) );
		}

		if ( $this->audit ) {
			$this->audit->log( 'note', $note_id, 'note_edited', array( 'application_id' => (int) $application_id ) );
		}

		// Decoded from the JSON actually written, so both write branches (and the
		// "no mentions key, keep what is stored" case) report the same thing.
		$mentions = array_map( 'intval', (array) json_decode( $mentions_json, true ) );
		$added    = array_diff( $mentions, $old );

		/**
		 * Fires after a private note is edited, once per successful save and never
		 * on a rejected one (a 409 conflict, a forbidden or empty edit, a failed
		 * write): nothing changed, so nobody should be told about it.
		 *
		 * `$mentions` is the stored list after the edit; `$added` is the subset the
		 * edit newly introduced, so a listener can act on new names only.
		 *
		 * @param int    $note_id        Note id.
		 * @param int    $application_id Application id.
		 * @param int[]  $mentions       Stored mention ids after the edit (empty by default).
		 * @param string $body           The new note body.
		 * @param int[]  $added          Ids in `$mentions` that were not there before.
		 */
		do_action( 'vakanssi/note/updated', $note_id, (int) $application_id, array_values( $mentions ), $body, array_values( $added ) );

		return $this->build_payload( (int) $application_id );
	}

	/**
	 * Delete a note. The author may delete their own; a moderator (passed
	 * `$can_moderate`, e.g. holds the delete-application capability) may delete
	 * any. The note must belong to the given application (IDOR guard).
	 *
	 * @param int  $application_id Application the note must belong to.
	 * @param int  $note_id        Note id.
	 * @param int  $user_id        Current user id.
	 * @param bool $can_moderate   Whether the caller may delete others' notes.
	 * @return array|\WP_Error The refreshed payload, or an error.
	 */
	public function delete_note( $application_id, $note_id, $user_id, $can_moderate = false ) {
		$note = $this->notes->find( (int) $note_id );
		if ( ! $note || (int) $note['application_id'] !== (int) $application_id ) {
			return new \WP_Error( 'vakanssi_not_found', __( 'Note not found.', 'vakanssi' ), array( 'status' => 404 ) );
		}
		if ( (int) $note['user_id'] !== (int) $user_id && ! $can_moderate ) {
			return new \WP_Error( 'vakanssi_forbidden', __( 'You can only delete your own notes.', 'vakanssi' ), array( 'status' => rest_authorization_required_code() ) );
		}

		$this->notes->delete( (int) $note_id );

		if ( $this->audit ) {
			$this->audit->log( 'note', (int) $note_id, 'note_deleted', array( 'application_id' => (int) $application_id ) );
		}

		return $this->build_payload( (int) $application_id );
	}

	/**
	 * Build the drawer notes payload (newest-first).
	 *
	 * Author names are resolved via `get_userdata()`, and the payload carries
	 * only `notes`. Each note's `mentions` is the stored id list (int[]).
	 *
	 * @param int $application_id Application id.
	 * @return array{notes: array<int, array<string, mixed>>}
	 */
	public function build_payload( $application_id ) {
		$rows  = $this->notes->for_application( (int) $application_id );
		$notes = array();
		foreach ( $rows as $row ) {
			$user = get_userdata( (int) $row['user_id'] );
			$ids  = array_values( array_map( 'intval', (array) json_decode( (string) $row['mentions'], true ) ) );
			$note = array(
				'id'       => (int) $row['id'],
				'user_id'  => (int) $row['user_id'],
				'body'     => (string) $row['body'],
				'author'   => $user ? $user->display_name : '',
				'mentions' => $ids,
			);

			// `when` is the stored `created_at`, raw UTC (`Y-m-d H:i:s`, no
			// zone), and stays so for API readers that already parse it.
			// Unlike the `when` of interviews, it is not a formatted site-time
			// string. `when_display` is what a person reads: site timezone, in the same
			// format the drawer's Activity tab prints beside it
			// (ApplicationsController::format_utc()). The drawer used to print
			// `when` itself, so a note and the activity row for it showed two
			// different clocks.
			$ts                   = strtotime( (string) $row['created_at'] . ' UTC' );
			$note['when']         = (string) $row['created_at'];
			$note['when_display'] = $ts ? wp_date( vakanssi_datetime_format(), $ts ) : '';
			$notes[]              = $note;
		}
		return array( 'notes' => $notes );
	}
}
