<?php
/**
 * Candidate repository.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Database\Repositories;

use Vakanssi\Database\Repository;
use Vakanssi\Support\EmailIdentity;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Persists candidates and deduplicates them by normalised email identity.
 */
class CandidateRepository extends Repository {

	/**
	 * Person-level enrichment keys allowed in the `meta` JSON blob. Anything else
	 * is dropped on write and ignored on read, so a hostile PATCH can't stash
	 * arbitrary data on the candidate row.
	 *
	 * @var string[]
	 */
	const META_KEYS = array( 'linkedin_url', 'country', 'website', 'headline', 'note' );

	/**
	 * {@inheritDoc}
	 */
	protected function table() {
		return 'candidates';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function formats() {
		return array(
			'email'            => '%s',
			'email_normalized' => '%s',
			'first_name'       => '%s',
			'last_name'        => '%s',
			'phone'            => '%s',
			'location'         => '%s',
			'source'           => '%s',
			'meta'             => '%s',
			'created_at'       => '%s',
			'updated_at'       => '%s',
		);
	}

	/**
	 * Find a candidate row by normalised email identity.
	 *
	 * @param string $identity   Normalised email.
	 * @param bool   $for_update Take a row lock (`SELECT ... FOR UPDATE`) instead
	 *                           of a plain snapshot read. Used only by the
	 *                           upsert_by_identity() identity-race retry below —
	 *                           see its docblock for why a plain read is not
	 *                           enough there. Every other caller keeps the
	 *                           default (cheap, non-locking) read.
	 * @return array<string, mixed>|null
	 */
	public function find_by_identity( $identity, $for_update = false ) {
		global $wpdb;

		if ( '' === $identity ) {
			return null;
		}

		$table = $this->full_table();

		if ( $for_update ) {
			$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_candidates; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
				$wpdb->prepare( 'SELECT * FROM %i WHERE email_normalized = %s LIMIT 1 FOR UPDATE', array( $table, $identity ) ),
				ARRAY_A
			);
		} else {
			$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_candidates; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
				$wpdb->prepare( 'SELECT * FROM %i WHERE email_normalized = %s LIMIT 1', array( $table, $identity ) ),
				ARRAY_A
			);
		}

		return $row ? $row : null;
	}

	/**
	 * Create or update a candidate, deduplicated by email identity.
	 *
	 * Email-less candidates (no derivable identity) are always created fresh,
	 * since NULL identities are exempt from the unique key.
	 *
	 * Two requests for the same NEW identity can both run the check above
	 * before either write lands, both see "no existing row", and both attempt
	 * to insert() — the `email_normalized` UNIQUE key then lets only one of
	 * those land; the other's insert() returns 0. A duplicate-key error aborts
	 * only the failed INSERT *statement*, not the whole transaction (InnoDB
	 * does not mark a transaction for mandatory rollback on ER_DUP_ENTRY, the
	 * way it does for e.g. a deadlock), so it is safe to keep querying here
	 * even though this runs inside CaptureService's Transaction — rather than
	 * surface that 0 as a failure, re-fetch the identity ONCE and adopt the
	 * winner's row.
	 *
	 * That re-fetch passes `$for_update = true`, and this matters: under
	 * MySQL's default REPEATABLE READ isolation, a transaction's consistent
	 * (plain-SELECT) snapshot is fixed at its FIRST read and does not refresh
	 * for later plain SELECTs in the same transaction — verified empirically
	 * against this project's own MySQL 8.0 instance while building this fix.
	 * The check above is that first read, taken before the winner's row
	 * existed, so a plain re-SELECT after the failed insert would keep reusing
	 * that same snapshot and see nothing — silently reproducing the exact bug
	 * this retry exists to fix. `FOR UPDATE` forces a current read of the
	 * just-committed row instead, and — since we hold that row lock into the
	 * fill-in update() right below — also serialises concurrent retries
	 * against each other.
	 *
	 * @param array<string, mixed> $data Candidate fields (email, first_name, …).
	 * @return int Candidate id (0 on failure).
	 */
	public function upsert_by_identity( array $data ) {
		$email    = isset( $data['email'] ) ? (string) $data['email'] : '';
		$identity = EmailIdentity::normalize( $email );

		// Store NULL (not '') when there is no identity, so the unique key allows
		// multiple email-less candidates.
		$data['email_normalized'] = '' !== $identity ? $identity : null;

		if ( '' !== $identity ) {
			$existing = $this->find_by_identity( $identity );
			if ( $existing ) {
				$this->fill_in_non_empty( (int) $existing['id'], $data );
				return (int) $existing['id'];
			}
		}

		$id = $this->insert( $data );
		if ( $id || '' === $identity ) {
			return $id;
		}

		// Lost the identity race — see the docblock above. Re-fetch ONCE; a
		// still-empty result here is a genuine failure (e.g. the unique key is
		// missing on a partially-migrated install and insert() failed for some
		// other reason), so it falls through to the same 0 this always returned.
		$existing = $this->find_by_identity( $identity, true );
		if ( ! $existing ) {
			return 0;
		}

		$this->fill_in_non_empty( (int) $existing['id'], $data );
		return (int) $existing['id'];
	}

	/**
	 * Apply newly-provided, non-empty values onto an existing candidate row.
	 * Fields left blank/absent in $data are never used to blank out an
	 * existing value. Shared by the found-on-first-check path and the
	 * identity-race retry path in upsert_by_identity() above.
	 *
	 * @param int                  $id   Existing candidate id.
	 * @param array<string, mixed> $data Candidate fields (email, first_name, …).
	 * @return void
	 */
	private function fill_in_non_empty( $id, array $data ) {
		$update = array();
		foreach ( array( 'first_name', 'last_name', 'phone', 'location' ) as $field ) {
			if ( ! empty( $data[ $field ] ) ) {
				$update[ $field ] = $data[ $field ];
			}
		}
		if ( $update ) {
			$this->update( $id, $update );
		}
	}

	/**
	 * A candidate's display name and email, for addressing or snapshotting.
	 *
	 * Both interview controllers hand-rolled this as a raw `$wpdb->get_row()`
	 * against the candidates table, byte-identical to each other and a third
	 * way of reading one row that {@see find()} already reads and that
	 * {@see \Vakanssi\Modules\Interviews\InterviewService::candidate_recipient()}
	 * resolves through this repository. Three shapes for one question is how a
	 * change lands on two of them.
	 *
	 * Empty strings for a missing candidate, never null, because every caller
	 * feeds the result straight into a stored snapshot column.
	 *
	 * @param int $candidate_id Candidate id.
	 * @return array{name:string, email:string}
	 */
	public function identity( $candidate_id ) {
		$blank = array(
			'name'  => '',
			'email' => '',
		);

		$candidate_id = (int) $candidate_id;
		if ( $candidate_id <= 0 ) {
			return $blank;
		}

		$row = $this->find( $candidate_id );
		if ( ! $row ) {
			return $blank;
		}

		return array(
			'name'  => trim( (string) ( $row['first_name'] ?? '' ) . ' ' . (string) ( $row['last_name'] ?? '' ) ),
			'email' => (string) ( $row['email'] ?? '' ),
		);
	}

	/**
	 * Decode a candidate's enrichment meta (allowlisted keys only).
	 *
	 * @param int $candidate_id Candidate id.
	 * @return array<string, string>
	 */
	public function get_meta( $candidate_id ) {
		$row = $this->find( (int) $candidate_id );
		if ( ! $row ) {
			return array();
		}

		$decoded = json_decode( (string) ( $row['meta'] ?? '' ), true );
		if ( ! is_array( $decoded ) ) {
			return array();
		}

		$out = array();
		foreach ( self::META_KEYS as $key ) {
			if ( isset( $decoded[ $key ] ) && '' !== (string) $decoded[ $key ] ) {
				$out[ $key ] = (string) $decoded[ $key ];
			}
		}

		return $out;
	}

	/**
	 * Merge an enrichment patch into a candidate's meta. Allowlisted keys only;
	 * a '' or null value removes the key. Returns false if the row is missing.
	 *
	 * @param int                    $candidate_id Candidate id.
	 * @param array<string, ?string> $patch       Key => value (allowlisted).
	 * @return bool
	 */
	public function set_meta( $candidate_id, array $patch ) {
		$current = $this->get_meta( (int) $candidate_id );
		if ( ! $this->find( (int) $candidate_id ) ) {
			return false;
		}

		foreach ( $patch as $key => $value ) {
			if ( ! in_array( $key, self::META_KEYS, true ) ) {
				continue;
			}
			$value = null === $value ? '' : (string) $value;
			if ( '' === $value ) {
				unset( $current[ $key ] );
			} else {
				$current[ $key ] = $value;
			}
		}

		return false !== $this->update( (int) $candidate_id, array( 'meta' => wp_json_encode( $current ) ) );
	}

	/**
	 * Atomically claim the next details-edit version.
	 *
	 * The whole point is that the comparison happens INSIDE the write. The
	 * previous details precondition did `SELECT` -> compare in PHP -> write, so
	 * two callers both passed the check before either wrote and one edit was
	 * silently lost. A conditional UPDATE makes the database arbitrate: exactly
	 * one caller matches, the other gets 0 rows and can be told to re-read.
	 *
	 * A monotonic counter rather than a timestamp because `updated_at` is a
	 * DATETIME with one-second resolution — two edits in the same second produced
	 * an identical token, so even a correct conditional UPDATE still matched for
	 * the loser. A counter cannot collide regardless of clock resolution.
	 *
	 * @param int $id       Row id.
	 * @param int $expected Version the caller last read.
	 * @return int Rows affected: 1 when the claim succeeded, 0 when it lost.
	 */
	public function claim_details_version( $id, $expected ) {
		global $wpdb;

		$table = $this->full_table();

		return (int) $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_candidates; no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
			$wpdb->prepare( 'UPDATE %i SET details_version = details_version + 1 WHERE id = %d AND details_version = %d', array( $table, (int) $id, (int) $expected ) )
		);
	}

	/**
	 * Bump the details-edit version unconditionally.
	 *
	 * For callers that did not opt into the precondition (legacy
	 * last-write-wins): they still have to advance the token, or a reader who
	 * DID opt in would keep a token that looks current after someone else's
	 * un-preconditioned edit.
	 *
	 * @param int $id Row id.
	 * @return void
	 */
	public function bump_details_version( $id ) {
		global $wpdb;

		$table = $this->full_table();

		$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_candidates; no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
			$wpdb->prepare( 'UPDATE %i SET details_version = details_version + 1 WHERE id = %d', array( $table, (int) $id ) )
		);
	}
}
