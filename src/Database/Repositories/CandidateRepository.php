<?php
/**
 * Candidate repository.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Database\Repositories;

use Vakanssi\Database\Repository;
use Vakanssi\Security\Sanitizer;
use Vakanssi\Support\EmailIdentity;
use Vakanssi\Support\Transaction;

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
	 * Key in the `meta` JSON blob for the person's earlier addresses: the
	 * address of each duplicate merged into this candidate. Not enrichment, so
	 * not in {@see META_KEYS}: never shown or edited, only read by the privacy
	 * tools so erasure, export and retention also reach data held under those
	 * addresses, and a request made with one finds the person. Written only by
	 * {@see add_other_emails()}.
	 */
	const OTHER_EMAILS_KEY = 'other_emails';

	/**
	 * Key in the `meta` JSON blob for the addresses staff replaced when editing
	 * the person's email. Erasure, export and retention of this person also
	 * reach data held under them (emails sent there, stored copies of their details),
	 * but unlike {@see OTHER_EMAILS_KEY} a request made WITH one does not find
	 * the person: the edit most often corrects a typo, and the typo address
	 * belongs to someone else. Kept as typed, so a plus tag or Gmail dots
	 * dropped by the edit are still covered. Written only by
	 * {@see add_replaced_emails()}.
	 */
	const REPLACED_EMAILS_KEY = 'replaced_emails';

	/**
	 * Free-text columns cut to their width in PHP before every write, in
	 * characters (Schema: varchar(191)). wpdb refuses an insert whose value is
	 * longer than its column, so a long name from an import or an edit failed
	 * with a generic error instead of being stored.
	 */
	const COLUMN_LENGTHS = array(
		'first_name' => 191,
		'last_name'  => 191,
		'location'   => 191,
	);

	/**
	 * Columns that refuse a longer value instead of cutting it, in characters
	 * (Schema: varchar(64)). A phone number cut short is a wrong number, so
	 * these are never cut: a staff edit is refused with a message naming the
	 * field and its limit ({@see too_long()}), and an importer drops the value
	 * and logs it. `applications.source` has the same width and is checked
	 * the same way.
	 */
	const REFUSED_LENGTHS = array(
		'phone'  => 64,
		'source' => 64,
	);

	/**
	 * The first field in `$fields` that is longer than its column allows.
	 *
	 * Measures the value as it would be stored (sanitize_text_field(), null
	 * bytes removed) and counts characters, as `varchar(n)` does under
	 * utf8mb4, so 64 Hebrew letters (128 bytes) fit. `mb_strlen()` is guarded
	 * because it is not compiled in everywhere; `strlen()` is the cautious
	 * fallback, refusing early on multibyte input rather than failing the
	 * write. Only the keys in {@see REFUSED_LENGTHS} are looked at.
	 *
	 * @param array<string, mixed> $fields Field => submitted value.
	 * @return \WP_Error|null A 400 error naming the field (data: `status`,
	 *                        `field`), or null when every field fits.
	 */
	public static function too_long( array $fields ) {
		foreach ( self::REFUSED_LENGTHS as $field => $max ) {
			if ( ! isset( $fields[ $field ] ) || ! is_scalar( $fields[ $field ] ) ) {
				continue;
			}

			$value  = Sanitizer::without_null_bytes( sanitize_text_field( (string) $fields[ $field ] ) );
			$length = function_exists( 'mb_strlen' ) ? mb_strlen( $value, 'UTF-8' ) : strlen( $value );
			if ( $length > $max ) {
				return new \WP_Error(
					'vakanssi_field_too_long',
					self::too_long_message( $field ),
					array(
						'status' => 400,
						'field'  => $field,
					)
				);
			}
		}

		return null;
	}

	/**
	 * The message for a field in {@see REFUSED_LENGTHS} that is too long.
	 *
	 * @param string $field Field key, `phone` or `source`.
	 * @return string The message, or '' for any other field.
	 */
	public static function too_long_message( $field ) {
		if ( 'phone' === $field ) {
			return sprintf(
				/* translators: %d: the most characters a phone number can have, e.g. 64. */
				__( 'The phone number can be at most %d characters.', 'vakanssi' ),
				self::REFUSED_LENGTHS['phone']
			);
		}

		if ( 'source' === $field ) {
			return sprintf(
				/* translators: %d: the most characters a source (where a candidate came from) can have, e.g. 64. */
				__( 'The source can be at most %d characters.', 'vakanssi' ),
				self::REFUSED_LENGTHS['source']
			);
		}

		return '';
	}

	/**
	 * Cut the free-text columns of a candidate write to their width.
	 *
	 * Public so a caller that applies a visible-text rule can cut first and
	 * check what will actually be stored.
	 *
	 * @param array<string, mixed> $data Column => value pairs.
	 * @return array<string, mixed>
	 */
	public static function fit_columns( array $data ) {
		foreach ( self::COLUMN_LENGTHS as $column => $max ) {
			if ( isset( $data[ $column ] ) && is_string( $data[ $column ] ) ) {
				$data[ $column ] = function_exists( 'mb_substr' ) ? mb_substr( $data[ $column ], 0, $max ) : substr( $data[ $column ], 0, $max );
			}
		}

		return $data;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param array<string, mixed> $data Column => value pairs.
	 * @return int
	 */
	public function insert( array $data ) {
		return parent::insert( self::fit_columns( $data ) );
	}

	/**
	 * {@inheritDoc}
	 *
	 * A write that changes a stored contact column (CONTACT_COLUMNS) also
	 * raises the candidate's details_version, in the same transaction, whoever writes
	 * it: the board orders a card's name and email by that counter
	 * (ApplicationShape `details_key`), so a change it does not see is never
	 * shown. Callers that already raised it (a details save's precondition)
	 * raise it once more, which is harmless: it only has to move.
	 *
	 * @param int                  $id   Primary key.
	 * @param array<string, mixed> $data Column => value pairs.
	 * @return int|false
	 */
	public function update( $id, array $data ) {
		$data = self::fit_columns( $data );
		if ( ! array_intersect_key( $data, array_flip( self::CONTACT_COLUMNS ) ) ) {
			return parent::update( $id, $data );
		}
		global $wpdb;
		$tx  = new Transaction( 'candidate_contact_write' );
		$was = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d FOR UPDATE', $this->full_table(), (int) $id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_candidates; locked read of the row this write changes, so it must be fresh.
		if ( '' !== (string) $wpdb->last_error ) {
			// The locked read failed (a lock wait timeout, a deadlock): write
			// nothing rather than a change the version would not record.
			$tx->rollback();
			return false;
		}
		// Only a write that changes a stored contact value raises it: every
		// UPDATE "changes" updated_at, so the affected-row count cannot tell.
		$moves  = $was && array_diff_assoc( array_map( 'strval', array_intersect_key( $data, array_flip( self::CONTACT_COLUMNS ) ) ), array_map( 'strval', $was ) );
		$result = parent::update( $id, $data );
		if ( false === $result ) {
			// Undo, and hand the caller the write's own error: the rollback's
			// query resets last_error, and callers read it ("Duplicate entry"
			// is a lost duplicate-email race, CandidateContactService::write()).
			$error = $wpdb->last_error;
			$tx->rollback();
			$wpdb->last_error = $error; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- restores the property the rollback cleared.
			return false;
		}
		// Both checked: a merge runs this inside its own transaction, and
		// after a failed statement nothing more may run (a deadlock rolls
		// the whole transaction back; what runs next commits on its own).
		if ( $moves ) {
			$this->bump_details_version( (int) $id );
			if ( '' !== (string) $wpdb->last_error ) {
				$tx->rollback();
				return false;
			}
		}

		return $tx->commit() ? $result : false;
	}

	/**
	 * Columns whose write changes what the board, the List and the drawer
	 * show as a candidate's contact details; see update().
	 */
	const CONTACT_COLUMNS = array( 'email', 'email_normalized', 'first_name', 'last_name', 'phone', 'location', 'meta' );

	/**
	 * The person's details upsert_by_identity() fills in but never replaces.
	 */
	const DETAIL_FIELDS = array( 'first_name', 'last_name', 'phone', 'location' );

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
	 * An existing person keeps their name, phone and location: a submitted
	 * value only fills a field that is empty on the stored row (owner decision
	 * 2026-11-15). The submitted values that differ from the stored ones are
	 * handed back through `$differing`, so a caller that creates an
	 * application can keep them on it.
	 *
	 * @param array<string, mixed>  $data      Candidate fields (email, first_name, …).
	 * @param array<string, string> $differing Out: field => submitted value, for each
	 *                                         submitted value the stored person kept
	 *                                         a different value for. Empty for a new person.
	 * @param bool                  $current   Find the person with a locking (current)
	 *                                         read, for a caller re-resolving inside a
	 *                                         transaction whose snapshot still shows a
	 *                                         row deleted since.
	 * @return int Candidate id (0 on failure).
	 */
	public function upsert_by_identity( array $data, &$differing = array(), $current = false ) {
		$differing = array();
		$email     = isset( $data['email'] ) ? (string) $data['email'] : '';
		$identity  = EmailIdentity::normalize( $email );

		// Store NULL (not '') when there is no identity, so the unique key allows
		// multiple email-less candidates.
		$data['email_normalized'] = '' !== $identity ? $identity : null;

		if ( '' !== $identity ) {
			$existing = $this->find_by_identity( $identity, (bool) $current );
			if ( $existing ) {
				$differing = $this->fill_in_empty( $existing, $data );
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

		$differing = $this->fill_in_empty( $existing, $data );
		return (int) $existing['id'];
	}

	/**
	 * Fill the existing candidate's EMPTY fields from the submitted values,
	 * and report the submitted values that differ from a stored one. A stored
	 * value is never replaced, and a blank submitted value never blanks one.
	 * Shared by the found-on-first-check path and the identity-race retry
	 * path in upsert_by_identity() above.
	 *
	 * A difference ignores case and spacing, and for a phone everything but
	 * the digits, so "+972 50-123 4567" does not differ from "+972501234567".
	 *
	 * @param array<string, mixed> $existing Existing candidate row.
	 * @param array<string, mixed> $data     Candidate fields (email, first_name, …).
	 * @return array<string, string> Field => submitted value that differs from the stored one.
	 */
	private function fill_in_empty( array $existing, array $data ) {
		$update    = array();
		$differing = array();
		foreach ( self::DETAIL_FIELDS as $field ) {
			$submitted = isset( $data[ $field ] ) ? trim( (string) $data[ $field ] ) : '';
			$stored    = isset( $existing[ $field ] ) ? trim( (string) $existing[ $field ] ) : '';
			if ( '' === $submitted ) {
				continue;
			}
			if ( '' === $stored ) {
				$update[ $field ] = $data[ $field ];
			} elseif ( self::comparable( $field, $submitted ) !== self::comparable( $field, $stored ) ) {
				$differing[ $field ] = $submitted;
			}
		}
		if ( $update ) {
			$this->update( (int) $existing['id'], $update );
		}

		return $differing;
	}

	/**
	 * A detail reduced to what makes it a different value.
	 *
	 * @param string $field Field name.
	 * @param string $value Value.
	 * @return string
	 */
	private static function comparable( $field, $value ) {
		if ( 'phone' === $field ) {
			return (string) preg_replace( '/\D+/', '', $value );
		}
		$value = (string) preg_replace( '/\s+/', ' ', $value );

		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );
	}

	/**
	 * Whether two values of a detail are the same value, by {@see comparable()}.
	 *
	 * @param string $field Field name.
	 * @param mixed  $a     One value.
	 * @param mixed  $b     The other.
	 * @return bool
	 */
	public static function same_detail( $field, $a, $b ) {
		return self::comparable( (string) $field, trim( (string) $a ) ) === self::comparable( (string) $field, trim( (string) $b ) );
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
	 * Key in the `meta` blob for what merges did not keep: one entry per
	 * merge, each the duplicate's values that differed from this person's.
	 * Staff-only; not enrichment, so never in {@see META_KEYS}. Written and
	 * cleared only through {@see set_meta()}.
	 */
	const MERGED_DETAILS_KEY = 'merged_details';

	/**
	 * Merge an enrichment patch into a candidate's meta. Allowlisted keys only;
	 * a '' or null value removes the key. Returns false if the row is missing.
	 * {@see MERGED_DETAILS_KEY} is kept unless the patch names it: a list
	 * replaces it, anything else removes it.
	 *
	 * @param int                    $candidate_id Candidate id.
	 * @param array<string, ?string> $patch       Key => value (allowlisted).
	 * @return bool
	 */
	public function set_meta( $candidate_id, array $patch ) {
		$current = $this->get_meta( (int) $candidate_id );
		$row     = $this->find( (int) $candidate_id );
		if ( ! $row ) {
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

		// Keep the earlier addresses: an enrichment edit must not drop them.
		$others = self::decode_other_emails( $row );
		if ( $others ) {
			$current[ self::OTHER_EMAILS_KEY ] = $others;
		}
		$replaced = self::decode_emails( $row, self::REPLACED_EMAILS_KEY );
		if ( $replaced ) {
			$current[ self::REPLACED_EMAILS_KEY ] = $replaced;
		}

		// Keep the merge record too: an enrichment edit must not drop it.
		$decoded = json_decode( (string) ( $row['meta'] ?? '' ), true );
		$merged  = array_key_exists( self::MERGED_DETAILS_KEY, $patch ) ? $patch[ self::MERGED_DETAILS_KEY ] : ( $decoded[ self::MERGED_DETAILS_KEY ] ?? null );
		if ( is_array( $merged ) && array() !== $merged ) {
			$current[ self::MERGED_DETAILS_KEY ] = array_values( $merged );
		}

		return false !== $this->update( (int) $candidate_id, array( 'meta' => wp_json_encode( $current ) ) );
	}

	/**
	 * The person's earlier addresses ({@see OTHER_EMAILS_KEY}).
	 *
	 * @param int $candidate_id Candidate id.
	 * @return string[]
	 */
	public function other_emails( $candidate_id ) {
		$row = $this->find( (int) $candidate_id );

		return $row ? self::decode_other_emails( $row ) : array();
	}

	/**
	 * The addresses staff replaced on this person ({@see REPLACED_EMAILS_KEY}).
	 *
	 * @param int $candidate_id Candidate id.
	 * @return string[]
	 */
	public function replaced_emails( $candidate_id ) {
		$row = $this->find( (int) $candidate_id );

		return $row ? self::replaced_emails_of( $row ) : array();
	}

	/**
	 * The addresses staff replaced, read from a candidate row.
	 *
	 * @param array<string, mixed> $row Candidate row.
	 * @return string[]
	 */
	public static function replaced_emails_of( array $row ) {
		return self::decode_emails( $row, self::REPLACED_EMAILS_KEY );
	}

	/**
	 * Every address the privacy tools must cover for this candidate row: the
	 * current one first, then the earlier ones, then the ones staff replaced.
	 * Empty values and repeats (ignoring case) are left out.
	 *
	 * @param array<string, mixed> $row Candidate row.
	 * @return string[]
	 */
	public static function privacy_emails( array $row ) {
		$out  = array();
		$seen = array();
		foreach ( array_merge( self::findable_emails( $row ), self::decode_emails( $row, self::REPLACED_EMAILS_KEY ) ) as $email ) {
			if ( ! in_array( strtolower( $email ), $seen, true ) ) {
				$seen[] = strtolower( $email );
				$out[]  = $email;
			}
		}

		return $out;
	}

	/**
	 * The addresses a privacy request can find this person by: the current one
	 * and the earlier ones (merged duplicates'), never the ones staff replaced.
	 * A merge carries these over as earlier addresses.
	 *
	 * @param array<string, mixed> $row Candidate row.
	 * @return string[]
	 */
	public static function findable_emails( array $row ) {
		$current = trim( (string) ( $row['email'] ?? '' ) );

		return array_values( array_filter( array_merge( array( $current ), self::decode_other_emails( $row ) ), 'strlen' ) );
	}

	/**
	 * Record an address staff replaced on this person, keeping the ones
	 * already there. Kept as typed; repeats are matched ignoring case. An
	 * address that is now the current one again is removed from the list, so
	 * changing back undoes the record. Other keys are untouched.
	 *
	 * @param int      $candidate_id Candidate id.
	 * @param string[] $emails       Replaced addresses.
	 * @return bool False when the row is missing or the write failed.
	 */
	public function add_replaced_emails( $candidate_id, array $emails ) {
		$row = $this->find( (int) $candidate_id );
		if ( ! $row ) {
			return false;
		}

		$seen     = array( strtolower( trim( (string) ( $row['email'] ?? '' ) ) ) );
		$replaced = array();
		foreach ( array_merge( self::decode_emails( $row, self::REPLACED_EMAILS_KEY ), $emails ) as $email ) {
			$email = trim( (string) $email );
			if ( '' === $email || in_array( strtolower( $email ), $seen, true ) ) {
				continue;
			}
			$seen[]     = strtolower( $email );
			$replaced[] = $email;
		}

		$meta = json_decode( (string) ( $row['meta'] ?? '' ), true );
		$meta = is_array( $meta ) ? $meta : array();
		if ( $replaced ) {
			$meta[ self::REPLACED_EMAILS_KEY ] = $replaced;
		} else {
			unset( $meta[ self::REPLACED_EMAILS_KEY ] );
		}

		return false !== $this->update( (int) $candidate_id, array( 'meta' => wp_json_encode( $meta ) ) );
	}

	/**
	 * Record earlier addresses on a candidate, keeping the ones already there.
	 * An address with the same identity as the candidate's current one, or as
	 * one already recorded, is skipped. Enrichment keys are untouched.
	 *
	 * @param int      $candidate_id Candidate id.
	 * @param string[] $emails       Addresses to add.
	 * @return bool False when the row is missing or the write failed.
	 */
	public function add_other_emails( $candidate_id, array $emails ) {
		$row = $this->find( (int) $candidate_id );
		if ( ! $row ) {
			return false;
		}

		$seen   = array_filter( array( EmailIdentity::normalize( (string) ( $row['email'] ?? '' ) ) ) );
		$others = array();
		foreach ( array_merge( self::decode_other_emails( $row ), $emails ) as $email ) {
			$email    = trim( (string) $email );
			$identity = EmailIdentity::normalize( $email );
			if ( '' === $identity || in_array( $identity, $seen, true ) ) {
				continue;
			}
			$seen[]   = $identity;
			$others[] = $email;
		}

		$meta = json_decode( (string) ( $row['meta'] ?? '' ), true );
		$meta = is_array( $meta ) ? $meta : array();
		if ( $others ) {
			$meta[ self::OTHER_EMAILS_KEY ] = $others;
		} else {
			unset( $meta[ self::OTHER_EMAILS_KEY ] );
		}

		return false !== $this->update( (int) $candidate_id, array( 'meta' => wp_json_encode( $meta ) ) );
	}

	/**
	 * Empty a candidate's whole `meta` blob: enrichment and earlier addresses.
	 * For anonymisation, where the row stays but nothing personal may.
	 *
	 * @param int $candidate_id Candidate id.
	 * @return bool
	 */
	public function clear_meta( $candidate_id ) {
		if ( ! $this->find( (int) $candidate_id ) ) {
			return false;
		}

		return false !== $this->update( (int) $candidate_id, array( 'meta' => wp_json_encode( array() ) ) );
	}

	/**
	 * Every candidate a privacy request for this address is about, in the
	 * order the privacy tools handle them: the one whose current address has
	 * this identity first, then each that recorded it as an earlier address (a
	 * merged duplicate's). An address staff replaced does not count: see
	 * {@see REPLACED_EMAILS_KEY}. Matched by identity ({@see EmailIdentity::normalize()}),
	 * as the current address is, so a plus tag or Gmail dots still match. One
	 * address can be both: a merged duplicate's address that later applied
	 * again as a new candidate.
	 *
	 * @param string $email Address from the privacy request.
	 * @return array<int, array<string, mixed>>
	 */
	public function find_all_for_privacy( $email ) {
		global $wpdb;

		$identity = EmailIdentity::normalize( (string) $email );
		if ( '' === $identity ) {
			return array();
		}

		$found   = array();
		$current = $this->find_by_identity( $identity );
		if ( $current ) {
			$found[ (int) $current['id'] ] = $current;
		}

		// Only a merge survivor records earlier addresses, so this reads few
		// rows. Matched in PHP by identity, which no LIKE on the stored text
		// can do (Gmail dots, plus tags, googlemail.com).
		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_candidates; no WordPress API reads plugin tables, and a privacy lookup must read fresh rows.
			$wpdb->prepare(
				'SELECT * FROM %i WHERE meta LIKE %s ORDER BY id ASC',
				array( $this->full_table(), '%' . $wpdb->esc_like( '"' . self::OTHER_EMAILS_KEY . '"' ) . '%' )
			),
			ARRAY_A
		);
		foreach ( (array) $rows as $candidate ) {
			if ( isset( $found[ (int) $candidate['id'] ] ) ) {
				continue;
			}
			foreach ( self::decode_other_emails( $candidate ) as $other ) {
				if ( EmailIdentity::normalize( $other ) === $identity ) {
					$found[ (int) $candidate['id'] ] = $candidate;
					break;
				}
			}
		}

		return array_values( $found );
	}

	/**
	 * The addresses the privacy tools may clear stored copies for when
	 * erasing or expiring this candidate: the current one, and each earlier
	 * one no other candidate holds. An earlier address (a merged duplicate's,
	 * or one staff replaced) that later applied again belongs to that new, live
	 * candidate too, and copies under it cannot be told apart, so it is left
	 * to them. The same goes for an address staff replaced on someone else too.
	 *
	 * @param array<string, mixed> $row Candidate row.
	 * @return string[]
	 */
	public function erasable_emails( array $row ) {
		$id        = (int) ( $row['id'] ?? 0 );
		$addresses = self::privacy_emails( $row );
		$current   = trim( (string) ( $row['email'] ?? '' ) );
		$elsewhere = count( $addresses ) > 1 ? $this->replaced_by_others( $id ) : array();

		return array_values(
			array_filter(
				$addresses,
				function ( $address ) use ( $id, $current, $elsewhere ) {
					if ( $address === $current ) {
						return true;
					}
					// Another candidate holds it only when they have the same
					// address as written: stored copies are matched that way
					// (ignoring case), so jane+b@ does not shield jane+a@.
					$written = strtolower( trim( $address ) );
					foreach ( $this->find_all_for_privacy( $address ) as $holder ) {
						if ( (int) $holder['id'] !== $id && in_array( $written, array_map( 'strtolower', self::findable_emails( $holder ) ), true ) ) {
							return false;
						}
					}
					return ! in_array( strtolower( trim( $address ) ), $elsewhere, true );
				}
			)
		);
	}

	/**
	 * The addresses other candidates have among the ones staff replaced,
	 * lower-cased: a placeholder corrected on two people, say. Stored copies
	 * are matched by the address as written, ignoring case, so copies under the
	 * same written address cannot be told apart and erasing one of them must
	 * leave it alone. Read in one pass per erasure. Not a lookup a privacy
	 * request uses ({@see REPLACED_EMAILS_KEY}).
	 *
	 * @param int $candidate_id The candidate being erased or expired.
	 * @return string[]
	 */
	private function replaced_by_others( $candidate_id ) {
		global $wpdb;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_candidates; no WordPress API reads plugin tables, and a privacy decision must read fresh rows.
			$wpdb->prepare(
				'SELECT id, meta FROM %i WHERE id <> %d AND meta LIKE %s',
				array( $this->full_table(), (int) $candidate_id, '%' . $wpdb->esc_like( '"' . self::REPLACED_EMAILS_KEY . '"' ) . '%' )
			),
			ARRAY_A
		);

		$out = array();
		foreach ( (array) $rows as $row ) {
			foreach ( self::replaced_emails_of( $row ) as $replaced ) {
				$out[] = strtolower( trim( $replaced ) );
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * Earlier addresses stored on a candidate row.
	 *
	 * @param array<string, mixed> $row Candidate row.
	 * @return string[]
	 */
	private static function decode_other_emails( array $row ) {
		return self::decode_emails( $row, self::OTHER_EMAILS_KEY );
	}

	/**
	 * A list of addresses stored under one key of a candidate row's meta.
	 *
	 * @param array<string, mixed> $row Candidate row.
	 * @param string               $key Meta key.
	 * @return string[]
	 */
	private static function decode_emails( array $row, $key ) {
		$meta = json_decode( (string) ( $row['meta'] ?? '' ), true );
		if ( ! is_array( $meta ) || ! isset( $meta[ $key ] ) || ! is_array( $meta[ $key ] ) ) {
			return array();
		}

		return array_values( array_filter( array_filter( $meta[ $key ], 'is_string' ), 'strlen' ) );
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

	/**
	 * Delete a candidate only while no application points at them.
	 *
	 * The erasure and the staff delete remove every application first, but an
	 * application captured for the person after that list was read would be
	 * left pointing at a deleted candidate. The check is in the DELETE itself,
	 * like RetentionService's NOT EXISTS: read-then-act is not a check.
	 *
	 * The row is locked first, so a capture holding lock_existing() is waited
	 * for: measured on MySQL 8.0, the bare DELETE deadlocked with that
	 * capture's INSERT and was killed, while lock-then-delete waits for the
	 * capture to commit and then deletes nothing.
	 *
	 * @param int $id Candidate id.
	 * @return int|false 1 when the person is gone (deleted now, or already
	 *                   gone), 0 when an application points at them, false on
	 *                   a database error (a lock wait timeout, a deadlock).
	 */
	public function delete_if_no_applications( $id ) {
		global $wpdb;

		$tx     = new Transaction( 'candidate_delete_guarded' );
		$exists = $this->lock_existing( (int) $id );
		$error  = $wpdb->last_error;
		if ( ! $exists ) {
			$tx->rollback();
			// Already gone (two deletes of one person) is success, as it was
			// before the guard.
			return '' === $error ? 1 : false;
		}

		$deleted = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom tables vakanssi_candidates and vakanssi_applications (candidates written, applications checked in the same statement); no WordPress API reads or writes plugin tables, and this result is not cached because it is a write.
			$wpdb->prepare( 'DELETE FROM %i WHERE id = %d AND NOT EXISTS ( SELECT 1 FROM %i WHERE candidate_id = %d )', array( $this->full_table(), (int) $id, vakanssi_table( 'applications' ), (int) $id ) )
		);
		if ( false === $deleted ) {
			$tx->rollback();
			return false;
		}

		return $tx->commit() ? (int) $deleted : false;
	}

	/**
	 * Whether the candidate still exists, holding the row locked until the
	 * caller's transaction ends, so a delete cannot remove the person before
	 * an application inserted for them commits.
	 *
	 * FOR UPDATE, not a shared lock: the capture goes on to write this row
	 * (the country and LinkedIn seeds), and on MariaDB 10.11 that upgrade from
	 * a shared lock deadlocked with a staff delete and lost the application.
	 *
	 * @param int         $id       Candidate id.
	 * @param string|null $identity Also require this normalised email ('' for
	 *                              a person without one), so a row the purge
	 *                              blanked or staff re-addressed is not this
	 *                              applicant. Null: any row with this id.
	 * @return bool False when the row is gone, no longer matches, or the read failed.
	 */
	public function lock_existing( $id, $identity = null ) {
		global $wpdb;

		if ( null === $identity ) {
			$found = $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE id = %d FOR UPDATE', array( $this->full_table(), (int) $id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_candidates; no WordPress API reads or writes plugin tables, and this locking read is not cached because a cached row would bypass the lock.
		} else {
			$found = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM %i WHERE id = %d AND COALESCE( email_normalized, '' ) = %s FOR UPDATE", array( $this->full_table(), (int) $id, (string) $identity ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_candidates; no WordPress API reads or writes plugin tables, and this locking read is not cached because a cached row would bypass the lock.
		}

		return null !== $found;
	}
}
