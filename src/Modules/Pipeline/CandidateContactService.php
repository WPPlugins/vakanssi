<?php
/**
 * Shared candidate contact + enrichment editing.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Pipeline;

use Vakanssi\Database\Repositories\CandidateRepository;
use Vakanssi\Modules\Intake\CaptureService;
use Vakanssi\Security\Sanitizer;
use Vakanssi\Support\EmailIdentity;
use Vakanssi\Support\Iso;
use Vakanssi\Support\Transaction;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The single write path for a candidate's person-level fields — contact details
 * on the `candidates` row (name/email/phone/location/source) and enrichment in
 * `candidates.meta` (linkedin_url/country/website/headline/note). Every
 * surface that edits a person calls this, the pipeline drawer included, so the
 * collision guard, validation, and storage never drift. Email is the dedup identity, so a change
 * that collides with a DIFFERENT candidate is rejected (409), never merged.
 *
 * Returns the list of changed logical field keys (for the caller's audit); the
 * caller owns which entity ('application' vs 'candidate') the audit records.
 *
 * A refusal about one field names it in its error data (`field`, the key the
 * edit sent), and the forms that call this mark that field: the drawer's Edit
 * details and the candidate profile. tests/Unit/StaffFormFieldErrorsTest.php
 * reads every error this path builds and fails on one about a field that
 * names none.
 */
final class CandidateContactService {

	/**
	 * Candidate-row text columns this service may write.
	 *
	 * @var string[]
	 */
	const ROW_FIELDS = array( 'first_name', 'last_name', 'phone', 'location', 'source' );

	/**
	 * Why this edit would be refused, or null when update() would accept it.
	 *
	 * Every refusal update() can make about the input lives in plan(), so this
	 * answers exactly as update() will. A caller that claims the edit token
	 * before it calls update() (the candidate profile, the drawer) asks here
	 * first: a refusal after the claim would spend the token, and the
	 * corrected save would then be reported as someone else's change. Reads
	 * only; nothing is written.
	 *
	 * @param int                  $candidate_id Candidate id.
	 * @param array<string, mixed> $fields       The edit.
	 * @return \WP_Error|null
	 */
	public function refusal( $candidate_id, array $fields ) {
		$changes = $this->changes( $candidate_id, $fields );

		return is_wp_error( $changes ) ? $changes : null;
	}

	/**
	 * The fields update() would change, or its refusal. Reads only. A caller
	 * that claims the edit token checks this first and does not claim for an
	 * edit that changes nothing: a claim cannot be given back safely where
	 * the tables have no transactions (MyISAM).
	 *
	 * @param int                  $candidate_id Candidate id.
	 * @param array<string, mixed> $fields       The edit.
	 * @return string[]|\WP_Error Changed field keys (possibly empty) or the refusal.
	 */
	public function changes( $candidate_id, array $fields ) {
		$candidate = ( new CandidateRepository() )->find( (int) $candidate_id );
		if ( ! $candidate ) {
			return new \WP_Error( 'vakanssi_not_found', __( 'Candidate not found.', 'vakanssi' ), array( 'status' => 404 ) );
		}
		$plan = $this->plan( $candidate, $fields );

		return is_wp_error( $plan ) ? $plan : $plan[2];
	}

	/**
	 * Apply person-field edits to a candidate.
	 *
	 * A caller that writes inside a transaction of its own (the drawer, the
	 * candidate profile) passes `$announce = false` and calls announce() once
	 * that transaction has committed, so `vakanssi/candidate/updated`
	 * listeners see committed data and never run while the row is locked.
	 *
	 * @param int                  $candidate_id Candidate id.
	 * @param array<string, mixed> $fields       Any subset of the editable fields.
	 * @param bool                 $announce     Fire `vakanssi/candidate/updated` here (default).
	 * @return string[]|\WP_Error Changed field keys (possibly empty) or an error.
	 */
	public function update( $candidate_id, array $fields, $announce = true ) {
		$repo      = new CandidateRepository();
		$candidate = $repo->find( (int) $candidate_id );
		if ( ! $candidate ) {
			return new \WP_Error( 'vakanssi_not_found', __( 'Candidate not found.', 'vakanssi' ), array( 'status' => 404 ) );
		}

		$plan = $this->plan( $candidate, $fields );
		if ( is_wp_error( $plan ) ) {
			return $plan;
		}
		list( $row_update, $meta_patch, $changed ) = $plan;

		if ( empty( $changed ) ) {
			return array();
		}

		$written = $this->write( $repo, $candidate, $row_update, $meta_patch, $changed );
		if ( $announce && ! is_wp_error( $written ) ) {
			self::announce( (int) $candidate['id'], $written );
		}

		return $written;
	}

	/**
	 * Every check on an edit, and what it would write. The only place an edit
	 * is refused for its input, so refusal() and update() cannot disagree; a
	 * new field's check belongs here. Reads only.
	 *
	 * @param array<string, mixed> $candidate The stored candidate row.
	 * @param array<string, mixed> $fields    The edit.
	 * @return array{0: array<string, string>, 1: array<string, string>, 2: string[]}|\WP_Error
	 *         [ row columns, meta keys, changed field keys ], or the refusal.
	 */
	private function plan( array $candidate, array $fields ) {
		// A phone number or source longer than its column is refused, never
		// cut: the write would otherwise fail with "Could not save the
		// changes.", which names nothing.
		$too_long = CandidateRepository::too_long( $fields );
		if ( $too_long ) {
			return $too_long;
		}

		$repo = new CandidateRepository();

		$row_update = array();
		$changed    = array();

		foreach ( self::ROW_FIELDS as $key ) {
			if ( ! array_key_exists( $key, $fields ) ) {
				continue;
			}
			$value = Sanitizer::without_null_bytes( sanitize_text_field( (string) $fields[ $key ] ) );
			// A changed phone number meets the apply form's rule and is
			// stored as the form stores it. One sent back unchanged is not
			// judged, so a number stored before 1.3.10 (or by an import) never
			// blocks an edit of another field.
			if ( 'phone' === $key && $value !== (string) $candidate['phone'] ) {
				$phone = CaptureService::checked_phone( $value );
				if ( is_wp_error( $phone ) ) {
					return $phone;
				}
				$value = $phone;
			}
			// Cut to the column first, so a long value sent again is not a change.
			$value = CandidateRepository::fit_columns( array( $key => $value ) )[ $key ];
			if ( $value !== (string) $candidate[ $key ] ) {
				$row_update[ $key ] = $value;
				$changed[]          = $key;
			}
		}

		// Email identity (collision guard). Blanking an already-email-less
		// candidate is a no-op, not an error (sourced candidates may have none);
		// blanking an EXISTING email is rejected.
		$skip_email_noop = array_key_exists( 'email', $fields )
			&& '' === (string) $fields['email']
			&& '' === (string) $candidate['email'];

		if ( array_key_exists( 'email', $fields ) && ! $skip_email_noop ) {
			$raw_email = (string) $fields['email'];
			$email     = sanitize_email( $raw_email );
			if ( '' === $email || ! is_email( $email ) || trim( $raw_email ) !== $email ) {
				return new \WP_Error(
					'vakanssi_invalid_email',
					__( 'Please enter a valid email address.', 'vakanssi' ),
					array(
						'status' => 400,
						'field'  => 'email',
					)
				);
			}

			$normalized = EmailIdentity::normalize( $email );
			$existing   = $repo->find_by_identity( $normalized );
			if ( $existing && (int) $existing['id'] !== (int) $candidate['id'] ) {
				return $this->email_conflict_error();
			}

			if ( $email !== (string) $candidate['email'] ) {
				$row_update['email']            = $email;
				$row_update['email_normalized'] = $normalized;
				$changed[]                      = 'email';
			}
		}

		// Enrichment meta (validate untrusted input; '' clears a key).
		$meta_patch   = array();
		$current_meta = $repo->get_meta( (int) $candidate['id'] );

		if ( array_key_exists( 'linkedin_url', $fields ) ) {
			$raw  = trim( (string) $fields['linkedin_url'] );
			$link = '' === $raw ? '' : (string) esc_url_raw( $raw, array( 'http', 'https' ) );
			if ( '' !== $raw && '' === $link ) {
				return new \WP_Error(
					'vakanssi_invalid_url',
					__( 'Enter a valid http(s) LinkedIn URL.', 'vakanssi' ),
					array(
						'status' => 400,
						'field'  => 'linkedin_url',
					)
				);
			}
			$current_link = (string) ( $current_meta['linkedin_url'] ?? '' );
			if ( $link !== $current_link ) {
				$meta_patch['linkedin_url'] = $link;
				$changed[]                  = 'linkedin_url';
			}
		}

		if ( array_key_exists( 'website', $fields ) ) {
			$raw  = trim( (string) $fields['website'] );
			$link = '' === $raw ? '' : (string) esc_url_raw( $raw, array( 'http', 'https' ) );
			if ( '' !== $raw && '' === $link ) {
				return new \WP_Error(
					'vakanssi_invalid_url',
					__( 'Enter a valid http(s) website URL.', 'vakanssi' ),
					array(
						'status' => 400,
						'field'  => 'website',
					)
				);
			}
			$current_link = (string) ( $current_meta['website'] ?? '' );
			if ( $link !== $current_link ) {
				$meta_patch['website'] = $link;
				$changed[]             = 'website';
			}
		}

		if ( array_key_exists( 'country', $fields ) ) {
			$code = strtoupper( sanitize_text_field( (string) $fields['country'] ) );
			if ( '' !== $code && ! isset( Iso::countries()[ $code ] ) ) {
				return new \WP_Error(
					'vakanssi_invalid_country',
					__( 'Choose a valid country.', 'vakanssi' ),
					array(
						'status' => 400,
						'field'  => 'country',
					)
				);
			}
			$current_code = (string) ( $current_meta['country'] ?? '' );
			if ( $code !== $current_code ) {
				$meta_patch['country'] = $code;
				$changed[]             = 'country';
			}
		}

		if ( array_key_exists( 'headline', $fields ) ) {
			$value         = sanitize_text_field( (string) $fields['headline'] );
			$current_value = (string) ( $current_meta['headline'] ?? '' );
			if ( $value !== $current_value ) {
				$meta_patch['headline'] = $value;
				$changed[]              = 'headline';
			}
		}

		if ( array_key_exists( 'note', $fields ) ) {
			$value         = sanitize_textarea_field( (string) $fields['note'] );
			$current_value = (string) ( $current_meta['note'] ?? '' );
			if ( $value !== $current_value ) {
				$meta_patch['note'] = $value;
				$changed[]          = 'note';
			}
		}

		return array( $row_update, $meta_patch, $changed );
	}

	/**
	 * Write a planned edit in one transaction.
	 *
	 * @param CandidateRepository   $repo       Repository.
	 * @param array<string, mixed>  $candidate  The stored candidate row.
	 * @param array<string, string> $row_update Candidate row columns.
	 * @param array<string, string> $meta_patch Candidate meta keys.
	 * @param string[]              $changed    Changed field keys.
	 * @return string[]|\WP_Error The changed keys, or the write's failure.
	 */
	private function write( CandidateRepository $repo, array $candidate, array $row_update, array $meta_patch, array $changed ) {
		$tx = new Transaction( 'candidate_contact' );

		if ( $row_update && false === $repo->update( (int) $candidate['id'], $row_update ) ) {
			// A concurrent capture can claim this email in the gap between the
			// find_by_identity() pre-check above and this write, so the write
			// itself collides with the email_normalized UNIQUE key instead of the
			// pre-check catching it. Map that specific DB error to the SAME 409 the
			// pre-check would have returned, rather than an opaque 500 — but only
			// when this write actually touched email AND the failure is genuinely a
			// duplicate-key rejection. Read last_error BEFORE the rollback, whose
			// own (successful) SQL would otherwise overwrite it.
			global $wpdb;
			$is_email_duplicate = array_key_exists( 'email', $row_update ) && false !== strpos( (string) $wpdb->last_error, 'Duplicate entry' );

			$tx->rollback();

			if ( $is_email_duplicate ) {
				return $this->email_conflict_error();
			}

			return new \WP_Error( 'vakanssi_update_failed', __( 'Could not save the changes.', 'vakanssi' ), array( 'status' => 500 ) );
		}

		// The address being replaced stays on file, so a later erasure, export
		// or retention run for this person still reaches what is held under it:
		// emails sent to it, stored copies of their details. It is not an address a
		// privacy request can find them by: the edit most often corrects a
		// typo, and the typo address is someone else's (see
		// CandidateRepository::REPLACED_EMAILS_KEY). Changing back removes it;
		// if someone else applies with it, erasable_emails() leaves it to them.
		if ( isset( $row_update['email'] ) && '' !== (string) $candidate['email']
			&& false === $repo->add_replaced_emails( (int) $candidate['id'], array( (string) $candidate['email'] ) )
		) {
			$tx->rollback();
			return new \WP_Error( 'vakanssi_update_failed', __( 'Could not save the changes.', 'vakanssi' ), array( 'status' => 500 ) );
		}

		if ( $meta_patch && false === $repo->set_meta( (int) $candidate['id'], $meta_patch ) ) {
			$tx->rollback();
			return new \WP_Error( 'vakanssi_update_failed', __( 'Could not save the changes.', 'vakanssi' ), array( 'status' => 500 ) );
		}

		if ( ! $tx->commit() ) {
			return new \WP_Error( 'vakanssi_update_failed', __( 'Could not save the changes.', 'vakanssi' ), array( 'status' => 500 ) );
		}

		return $changed;
	}

	/**
	 * Tell listeners a person's fields changed, once the change is committed.
	 *
	 * @param int      $candidate_id Candidate id.
	 * @param string[] $changed      Changed field keys.
	 * @return void
	 */
	public static function announce( $candidate_id, array $changed ) {
		if ( array() === $changed ) {
			return;
		}

		/**
		 * Fires after a candidate's person-level fields (contact details and/or
		 * enrichment) are updated and the change is committed — the single
		 * write path every surface that edits a person goes through, the
		 * pipeline drawer
		 * ({@see \Vakanssi\Modules\Pipeline\ApplicationDetailsService::update()})
		 * included. Not fired on a merge (which has its own
		 * `vakanssi/candidate/merged`) or on candidate creation.
		 *
		 * @since 0.32.0
		 *
		 * @param int      $candidate_id Candidate id.
		 * @param string[] $changed      Changed field keys (no old/new values —
		 *                               contact fields may include PII in a
		 *                               listener's own lookup, but this array
		 *                               itself carries only field names).
		 */
		do_action( 'vakanssi/candidate/updated', (int) $candidate_id, $changed );
	}

	/**
	 * The 409 a candidate email collision returns — whether caught by the
	 * find_by_identity() pre-check (a different candidate already owns this
	 * identity) or by the database's email_normalized UNIQUE key rejecting the
	 * write itself (a candidate claimed the email between the pre-check and this
	 * write). Both paths must return the identical error.
	 *
	 * @return \WP_Error
	 */
	private function email_conflict_error() {
		$message = __( 'Another candidate already uses this email.', 'vakanssi' );

		return new \WP_Error(
			'vakanssi_email_conflict',
			$message,
			array(
				'status' => 409,
				'field'  => 'email',
			)
		);
	}
}
