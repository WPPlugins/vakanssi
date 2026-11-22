<?php
/**
 * WordPress personal-data exporter for candidates.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Privacy;

use Vakanssi\Database\Schema;
use Vakanssi\Database\Repositories\ApplicationMetaRepository;
use Vakanssi\Database\Repositories\ApplicationRepository;
use Vakanssi\Database\Repositories\CandidateRepository;
use Vakanssi\Database\Repositories\FileRepository;
use Vakanssi\Database\Repositories\EmailRepository;
use Vakanssi\Database\Repositories\InterviewRepository;
use Vakanssi\Database\Repositories\NoteRepository;
use Vakanssi\Modules\Pipeline\ApplicationShape;
use Vakanssi\Modules\Pipeline\PersonEnrichment;
use Vakanssi\Modules\Pipeline\StageService;
use Vakanssi\Security\ProtectedStorage;
use Vakanssi\Support\EmailIdentity;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugs candidate data into the WordPress Tools → Export Personal Data flow, so a
 * subject-access request returns the candidate profile and their applications.
 *
 * The sections read from a table of their own (notes, emails, interviews)
 * take their export group from {@see PersonalDataCategories}, the declaration
 * the erasure cascade reads too, so each is named in one place.
 */
class PrivacyExporter {

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'add_exporter' ) );
		add_action( 'wp_privacy_personal_data_export_file_created', array( $this, 'add_files_to_archive' ), 10, 4 );
	}

	/**
	 * Directory the CV files are placed in inside the subject's export archive.
	 */
	const ARCHIVE_DIR = 'curriculum-vitae';

	/**
	 * Add the subject's retained CV files to their personal-data export archive.
	 *
	 * Article 15(3) entitles the subject to "a copy of the personal data
	 * undergoing processing". The exporter callback can only return name/value
	 * pairs, so on its own it discloses the CV by NAME and the subject never
	 * receives the file. This runs after core has built the archive and appends
	 * the bytes to it.
	 *
	 * The bytes are written ONLY into the archive core already created — never
	 * as a loose file — so no readable CV is ever placed in the web-reachable
	 * exports directory. That archive already carries the subject's full
	 * dossier (name, email, cover letter, custom answers, recruiter notes)
	 * under core's 32-character random filename and expiry, so the CV does not
	 * change what the artefact is; withholding only the CV from it would be
	 * inconsistent, not safer.
	 *
	 * In core deliberately: GDPR obligations must never depend on which
	 * modules are active.
	 *
	 * @param string $archive_pathname     Absolute path to the export zip.
	 * @param string $archive_url          Public URL of the archive (unused).
	 * @param string $html_report_pathname Path to the HTML report (unused).
	 * @param int    $request_id           Export request id.
	 * @return void
	 */
	public function add_files_to_archive( $archive_pathname, $archive_url, $html_report_pathname, $request_id ) {
		/**
		 * Filter whether the subject's CV files are added to their export
		 * archive. Turning this off leaves the export naming the CV without
		 * enclosing it, which is very likely an incomplete Article 15 response —
		 * only for operators who have taken their own legal advice.
		 *
		 * @param bool $include Whether to include the files. Default true.
		 */
		if ( ! apply_filters( 'vakanssi/privacy/export_cv_files', true ) ) {
			return;
		}

		if ( ! class_exists( '\ZipArchive' ) || ! function_exists( 'wp_get_user_request' ) ) {
			return;
		}

		$request = wp_get_user_request( (int) $request_id );
		if ( ! $request || 'export_personal_data' !== $request->action_name || '' === (string) $request->email ) {
			return;
		}

		$paths = array();
		foreach ( ( new CandidateRepository() )->find_all_for_privacy( (string) $request->email ) as $candidate ) {
			$paths += $this->exportable_file_paths( (int) $candidate['id'] );
		}
		if ( array() === $paths ) {
			return;
		}

		$zip = new \ZipArchive();
		if ( true !== $zip->open( $archive_pathname ) ) {
			return;
		}
		foreach ( $paths as $entry => $path ) {
			$zip->addFile( $path, $entry );
		}
		$zip->close();
	}

	/**
	 * Resolve every CV still on disk for a candidate, keyed by the archive entry
	 * name to store it under.
	 *
	 * Entry names are prefixed with the file's id, so two applications that both
	 * attached `cv.pdf` do not collide and overwrite each other, and run through
	 * {@see ProtectedStorage::safe_filename()} so a hostile original name cannot
	 * traverse out of the archive directory or spoof its extension. Files whose
	 * bytes are already gone (erased, retention-purged, or a storage root that
	 * moved) are simply skipped: this discloses what is retained, and inventing
	 * an entry for a file that no longer exists would misreport that.
	 *
	 * ALL of the candidate's applications are walked, not just the current
	 * exporter page. This hook fires once, after the last page, so paging here
	 * would silently drop every CV past the first batch.
	 *
	 * @param int $candidate_id Candidate id.
	 * @return array<string, string> Archive entry name => absolute path.
	 */
	private function exportable_file_paths( $candidate_id ) {
		$files   = new FileRepository();
		$storage = new ProtectedStorage();
		$paths   = array();

		// One query for the whole candidate, not one per application. This loop
		// is genuinely unbounded — it must walk EVERY application (see above),
		// so a candidate with 200 of them ran 201 queries here.
		$app_ids = array_map( 'intval', (array) ( new ApplicationRepository() )->ids_for_candidate( $candidate_id ) );
		$by_app  = $files->for_applications( $app_ids );

		foreach ( $app_ids as $app_id ) {
			foreach ( ( isset( $by_app[ $app_id ] ) ? $by_app[ $app_id ] : array() ) as $file ) {
				$path = $storage->resolve_path( (string) $file['path'] );
				if ( false === $path ) {
					continue;
				}

				$name  = ProtectedStorage::safe_filename( (string) $file['filename'] );
				$name  = '' !== $name ? $name : 'cv-' . (int) $file['id'];
				$entry = self::ARCHIVE_DIR . '/' . (int) $file['id'] . '-' . $name;

				$paths[ $entry ] = $path;
			}
		}

		return $paths;
	}

	/**
	 * Register the exporter.
	 *
	 * @param array<string, mixed> $exporters Exporters.
	 * @return array<string, mixed>
	 */
	public function add_exporter( $exporters ) {
		$exporters['vakanssi-candidate'] = array(
			'exporter_friendly_name' => __( 'Hiring: candidate data', 'vakanssi' ),
			'callback'               => array( $this, 'export' ),
		);

		return $exporters;
	}

	/**
	 * Applications exported per call.
	 *
	 * Matches {@see PrivacyEraser::BATCH_SIZE}: the two halves of the same
	 * feature should cost the same per request.
	 */
	const BATCH_SIZE = 25;

	/**
	 * A stored date as the export prints it: the stored UTC value, saying so.
	 *
	 * Every date column here is written in UTC (`current_time( 'mysql', true )`,
	 * `gmdate()`, or an imported post's `post_date_gmt`), and printed bare it
	 * reads as local time to the person reading their own export. Labelled rather than converted, so the value
	 * is the one on record and the same on every site. Anything that is not a
	 * MySQL datetime (empty, a zero date) is returned as it is.
	 *
	 * @param string $value MySQL datetime, UTC.
	 * @return string
	 */
	public static function utc( $value ) {
		$value = (string) $value;

		return 1 === preg_match( '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value ) && '0000-00-00 00:00:00' !== $value
			? $value . ' UTC'
			: $value;
	}

	/**
	 * Export a candidate's data by email, one bounded batch per call.
	 *
	 * `$page` used to be ignored: every one of a candidate's applications was
	 * walked in a single call with several per-application queries each (200
	 * applications measured 1,614 queries), so a heavy candidate could time out
	 * their own subject-access request. The eraser was already batched at 25 per
	 * page; this now matches it.
	 *
	 * Unlike the eraser — which works through a SHRINKING id list and so must
	 * always take the head of it — an export mutates nothing, so plain
	 * `$page`-based offsetting over a stable, id-ordered list is correct.
	 *
	 * The candidate profile, and anything else that hangs off the person rather
	 * than one application, is emitted on page 1 only; repeating it on every
	 * page would duplicate it in the subject's archive.
	 *
	 * @param string $email Email address.
	 * @param int    $page  1-based page number.
	 * @return array{data: array<int, mixed>, done: bool}
	 */
	public function export( $email, $page = 1 ) {
		$matches = ( new CandidateRepository() )->find_all_for_privacy( $email );
		$page    = max( 1, (int) $page );

		/**
		 * Filter how many applications the privacy exporter returns per call.
		 *
		 * @param int $batch Batch size. Default 25.
		 */
		$batch = max( 1, (int) apply_filters( 'vakanssi/privacy/exporter_batch', self::BATCH_SIZE ) );

		// One address can be about more than one candidate (a merged
		// duplicate's address that applied again): each gets its own run of
		// pages, one after the other, and the export is done after the last.
		$last = count( $matches ) - 1;
		foreach ( $matches as $index => $candidate ) {
			$pages = max( 1, (int) ceil( count( ( new ApplicationRepository() )->ids_for_candidate( (int) $candidate['id'] ) ) / $batch ) );
			if ( $page <= $pages ) {
				$result         = $this->export_candidate( $candidate, $email, $page, $batch );
				$result['done'] = $index === $last && $page >= $pages;

				return $result;
			}
			$page -= $pages;
		}

		return array(
			'data' => array(),
			'done' => true,
		);
	}

	/**
	 * One page of one candidate's export.
	 *
	 * @param array<string, mixed> $candidate Candidate row.
	 * @param string               $email     Address the export was requested for.
	 * @param int                  $page      1-based page within this candidate.
	 * @param int                  $batch     Applications per page.
	 * @return array{data: array<int, mixed>, done: bool}
	 */
	private function export_candidate( array $candidate, $email, $page, $batch ) {
		$candidate_id = (int) $candidate['id'];
		$first_page   = 1 === $page;

		$profile_items = array(
			array(
				'name'  => __( 'Name', 'vakanssi' ),
				'value' => trim( $candidate['first_name'] . ' ' . $candidate['last_name'] ),
			),
			array(
				'name'  => __( 'Email', 'vakanssi' ),
				'value' => $candidate['email'],
			),
			array(
				'name'  => __( 'Phone', 'vakanssi' ),
				'value' => $candidate['phone'],
			),
			array(
				'name'  => __( 'Location', 'vakanssi' ),
				'value' => $candidate['location'],
			),
		);

		// Earlier addresses (merged duplicates', or ones staff replaced): theirs too.
		$earlier = array_slice( CandidateRepository::privacy_emails( $candidate ), 1 );
		if ( $earlier ) {
			$profile_items[] = array(
				'name'  => __( 'Other email addresses', 'vakanssi' ),
				'value' => implode( ', ', $earlier ),
			);
		}

		// Person-level enrichment (candidate-canonical store) — only non-empty
		// keys come back from get_meta(), so an unset field is simply omitted
		// rather than exported as a blank value.
		$enrichment_labels = array(
			'linkedin_url' => __( 'LinkedIn', 'vakanssi' ),
			'country'      => __( 'Country', 'vakanssi' ),
			'website'      => __( 'Website', 'vakanssi' ),
			'headline'     => __( 'Headline', 'vakanssi' ),
			'note'         => __( 'Recruiter note', 'vakanssi' ),
		);
		$enrichment        = ( new CandidateRepository() )->get_meta( $candidate_id );
		foreach ( $enrichment_labels as $key => $label ) {
			if ( ! empty( $enrichment[ $key ] ) ) {
				$profile_items[] = array(
					'name'  => $label,
					'value' => (string) $enrichment[ $key ],
				);
			}
		}

		$data = array();
		if ( $first_page ) {
			$data[] = array(
				'group_id'    => 'vakanssi_candidate',
				'group_label' => __( 'Candidate profile', 'vakanssi' ),
				'item_id'     => 'vakanssi-candidate-' . $candidate_id,
				'data'        => $profile_items,
			);
		}

		$stages     = new StageService();
		$meta       = new ApplicationMetaRepository();
		$files      = new FileRepository();
		$interviews = new InterviewRepository();
		$notes      = new NoteRepository();
		$emails     = new EmailRepository();

		// Canonical LinkedIn (candidate-first, falls back to the newest
		// application's raw meta) — the same resolver ApplicationsController
		// overlays onto the REST payload, so this export shows what the UI
		// shows instead of a possibly-stale raw application_meta row.
		// Every application: the export answers the person, not a viewer
		// whose assignments would narrow the fallback.
		$resolved = ( new PersonEnrichment() )->resolve( $candidate_id, true );

		$applications = ( new ApplicationRepository() )->for_candidate( $candidate_id, $batch, ( $page - 1 ) * $batch );

		// Every child table this page needs, read once for the whole batch.
		// Each application used to name its own stage and pull its own meta,
		// files, notes, emails and interviews with a query apiece, so the
		// cost of a page grew with its size. The batched reads below cost the
		// same whatever the page size. The
		// per-application readers are still the source of truth for row shape
		// and order — the batched twins select the same columns with the same
		// ORDER BY, and a missing key coalesces to the same empty array the
		// single reader returns. BatchedRepositoryReadsTest asserts that pair by
		// pair, because a batched read that drops rows would under-disclose an
		// Article 15 request.
		$app_ids   = array();
		$stage_ids = array();
		foreach ( $applications as $application ) {
			$app_ids[]   = (int) $application['id'];
			$stage_ids[] = (int) $application['stage_id'];
		}

		$stages->find_many( $stage_ids );
		$meta_by_app   = $meta->all_for_applications( $app_ids );
		$files_by_app  = $files->for_applications( $app_ids );
		$notes_by_app  = $notes->for_applications( $app_ids );
		$emails_by_app = $emails->for_applications( $app_ids );
		// Read only when the table physically exists, so an export never fails
		// on a missing table and still includes every row that is there.
		$interviews_by_app = Schema::table_exists( 'interviews' ) ? $interviews->for_applications( $app_ids ) : array();

		foreach ( $applications as $application ) {
			$app_id = (int) $application['id'];
			// A cache hit after find_many() above; still the same resolver, so
			// an id the batch could not resolve behaves exactly as before.
			$stage = $stages->find( (int) $application['stage_id'] );

			$items = array(
				array(
					'name'  => __( 'Position', 'vakanssi' ),
					'value' => $application['job_title'],
				),
				array(
					'name'  => __( 'Stage', 'vakanssi' ),
					'value' => $stage ? $stage['name'] : '',
				),
				array(
					'name'  => __( 'Status', 'vakanssi' ),
					// By name, in the export's language, as the drawer and the
					// printed sheet show it; never the stored value.
					'value' => ApplicationShape::status_label( (string) $application['status'] ),
				),
				array(
					'name'  => _x( 'Applied', 'date the candidate applied', 'vakanssi' ),
					'value' => self::utc( (string) $application['created_at'] ),
				),
				array(
					'name'  => __( 'Consent given', 'vakanssi' ),
					'value' => $application['consent_given'] ? __( 'Yes', 'vakanssi' ) : __( 'No', 'vakanssi' ),
				),
			);

			// The team's star rating is an opinion about the applicant, so it is
			// their personal data too. 0 means not rated.
			$rating = isset( $application['rating'] ) ? (int) $application['rating'] : 0;
			if ( $rating > 0 ) {
				$items[] = array(
					'name'  => __( 'Rating', 'vakanssi' ),
					/* translators: %d: rating out of four. */
					'value' => sprintf( __( 'Rated %d of 4', 'vakanssi' ), $rating ),
				);
			}

			// Cover letter, if the applicant supplied one.
			$app_meta = isset( $meta_by_app[ $app_id ] ) ? $meta_by_app[ $app_id ] : array();
			if ( ! empty( $app_meta['cover_letter'] ) ) {
				$items[] = array(
					'name'  => __( 'Cover letter', 'vakanssi' ),
					'value' => (string) $app_meta['cover_letter'],
				);
			}

			// LinkedIn profile URL — canonical/resolved value, not the raw
			// application_meta row (which may be stale once a candidate-level
			// value exists).
			if ( '' !== $resolved['linkedin_url'] ) {
				$items[] = array(
					'name'  => __( 'LinkedIn profile', 'vakanssi' ),
					'value' => $resolved['linkedin_url'],
				);
			}

			// Uploaded CV / attachments. The row names the retained file; the
			// bytes themselves are added to the export archive by
			// {@see add_files_to_archive()}, so the subject receives a copy and
			// not just a filename.
			foreach ( ( isset( $files_by_app[ $app_id ] ) ? $files_by_app[ $app_id ] : array() ) as $file ) {
				$items[] = array(
					'name'  => __( 'Uploaded CV / attachment', 'vakanssi' ),
					'value' => sprintf(
						/* translators: 1: original filename, 2: MIME type, 3: upload date, 4: folder name inside the downloaded export archive. */
						__( '%1$s (%2$s, uploaded %3$s). The file itself is included in this export, in the %4$s folder.', 'vakanssi' ),
						(string) $file['filename'],
						(string) $file['mime'],
						self::utc( (string) $file['created_at'] ),
						self::ARCHIVE_DIR . '/'
					),
				);
			}

			// Submission context stored with the application (referrer / country).
			$payload = json_decode( (string) $application['payload'], true );
			if ( is_array( $payload ) ) {
				if ( ! empty( $payload['referrer'] ) ) {
					$items[] = array(
						'name'  => __( 'Referrer', 'vakanssi' ),
						'value' => (string) $payload['referrer'],
					);
				}
				// The utm_* tags of the link the applicant arrived through.
				$utm = isset( $payload['utm'] ) && is_array( $payload['utm'] ) ? $payload['utm'] : array();
				foreach (
					array(
						'source'   => __( 'Campaign source', 'vakanssi' ),
						'medium'   => __( 'Campaign medium', 'vakanssi' ),
						'campaign' => __( 'Campaign name', 'vakanssi' ),
					) as $key => $name
				) {
					if ( isset( $utm[ $key ] ) && is_scalar( $utm[ $key ] ) && '' !== (string) $utm[ $key ] ) {
						$items[] = array(
							'name'  => $name,
							'value' => (string) $utm[ $key ],
						);
					}
				}
				if ( ! empty( $payload['ip_country'] ) ) {
					$items[] = array(
						'name'  => __( 'Country (from IP)', 'vakanssi' ),
						'value' => (string) $payload['ip_country'],
					);
				}
			}

			$data[] = array(
				'group_id'    => 'vakanssi_applications',
				'group_label' => __( 'Job applications', 'vakanssi' ),
				'item_id'     => 'vakanssi-application-' . $app_id,
				'data'        => $items,
			);

			// Recruiter notes written about this candidate. Previously withheld as
			// "subjective staff records" while the eraser deleted them anyway —
			// the owner has ratified the consistent position: anything the plugin
			// destroys as the subject's personal data is disclosed to them.
			//
			// The note BODY is exported; the author's identity is not. It is a
			// third party's personal data riding inside the subject's own record,
			// and GDPR Art. 15(4) is explicit that a copy must not adversely
			// affect others' rights. The same reasoning keeps interviewer
			// identities out below.
			foreach ( ( isset( $notes_by_app[ $app_id ] ) ? $notes_by_app[ $app_id ] : array() ) as $note ) {
				$note_body = (string) $note['body'];

				// Nor a mentioned teammate's display name: an @mention inserts it
				// into the body as literal "@Full Name " text, and a site can hold
				// such notes whichever build it runs now. {@see redact_teammate_names()}
				// replaces only those "@Name" insertions (case-insensitively, longest
				// name first); bare prose that happens to mention a teammate by name
				// is left alone, since that is the candidate's own note text, not a
				// staff identity the plugin attached.
				$note_body = $this->redact_teammate_names( $note_body, isset( $note['mentions'] ) ? (string) $note['mentions'] : '' );

				$data[] = array(
					'group_id'    => PersonalDataCategories::CATEGORIES['notes']['export_group'],
					'group_label' => __( 'Recruiter notes', 'vakanssi' ),
					'item_id'     => 'vakanssi-note-' . (int) $note['id'],
					'data'        => array(
						array(
							'name'  => __( 'Position', 'vakanssi' ),
							'value' => (string) $application['job_title'],
						),
						array(
							'name'  => __( 'Date', 'vakanssi' ),
							'value' => self::utc( (string) $note['created_at'] ),
						),
						array(
							'name'  => __( 'Note', 'vakanssi' ),
							'value' => $note_body,
						),
					),
				);
			}

			// Emails the plugin sent TO THIS CANDIDATE. The recipient address and
			// subject line are their personal data; the `error` column can carry
			// third-party SMTP detail and is operational, so it is left out.
			//
			// `for_application()` returns every logged send on the application,
			// and several of those went to staff, not to the candidate:
			// `recruiter_notification` to the hiring team, `interview_invite` to
			// each interviewer, `booking_confirmed_organizer` to the organiser,
			// and any teammate or system row. Exporting those under "Emails sent
			// to you" handed the candidate their recruiters' and interviewers'
			// addresses plus internal subject lines. Only rows addressed to the
			// candidate themselves belong in their export.
			foreach ( ( isset( $emails_by_app[ $app_id ] ) ? $emails_by_app[ $app_id ] : array() ) as $sent ) {
				if ( ! $this->addressed_to_candidate( $sent, $candidate, $email ) ) {
					continue;
				}
				$data[] = array(
					'group_id'    => PersonalDataCategories::CATEGORIES['emails']['export_group'],
					'group_label' => __( 'Emails sent to you', 'vakanssi' ),
					'item_id'     => 'vakanssi-email-' . (int) $sent['id'],
					'data'        => array(
						array(
							'name'  => __( 'Position', 'vakanssi' ),
							'value' => (string) $application['job_title'],
						),
						array(
							'name'  => __( 'Recipient', 'vakanssi' ),
							'value' => (string) $sent['recipient'],
						),
						array(
							'name'  => __( 'Subject', 'vakanssi' ),
							'value' => (string) $sent['subject'],
						),
						array(
							'name'  => __( 'Status', 'vakanssi' ),
							'value' => (string) $sent['status'],
						),
						array(
							'name'  => __( 'Sent', 'vakanssi' ),
							'value' => self::utc( (string) ( null === $sent['sent_at'] ? $sent['created_at'] : $sent['sent_at'] ) ),
						),
					),
				);
			}

			// Interviews scheduled for this application: the factual scheduling
			// data plus the interview notes, which the eraser removes and are
			// therefore disclosed too. Interviewer identities stay out — third
			// parties' data, per the note-author reasoning above.
			foreach ( ( isset( $interviews_by_app[ $app_id ] ) ? $interviews_by_app[ $app_id ] : array() ) as $interview ) {
				$data[] = array(
					'group_id'    => PersonalDataCategories::CATEGORIES['interviews']['export_group'],
					'group_label' => __( 'Interviews', 'vakanssi' ),
					'item_id'     => 'vakanssi-interview-' . (int) $interview['id'],
					'data'        => array(
						array(
							'name'  => __( 'Position', 'vakanssi' ),
							'value' => (string) $application['job_title'],
						),
						array(
							'name'  => __( 'Scheduled', 'vakanssi' ),
							'value' => self::utc( (string) $interview['scheduled_at'] ),
						),
						array(
							'name'  => __( 'Mode', 'vakanssi' ),
							'value' => (string) $interview['mode'],
						),
						array(
							'name'  => __( 'Location', 'vakanssi' ),
							'value' => (string) $interview['location'],
						),
						array(
							'name'  => __( 'Status', 'vakanssi' ),
							'value' => (string) $interview['status'],
						),
						array(
							'name'  => __( 'Duration (minutes)', 'vakanssi' ),
							'value' => (string) (int) $interview['duration'],
						),
						array(
							'name'  => __( 'Interview notes', 'vakanssi' ),
							'value' => (string) $interview['notes'],
						),
					),
				);
			}
		}

		// Rows the sections above do not cover: applicant rows in plugin tables
		// with no section of their own, and application meta no line above
		// shows. See AdditionalRecords.
		foreach ( ( new AdditionalRecords() )->export_items( $candidate_id, $applications, $meta_by_app, $first_page ) as $item ) {
			$data[] = $item;
		}

		// A short page means this was the last one. A page that came back exactly
		// full promises one more call, which may legitimately return nothing —
		// the same shape WP core's own paginated exporters use.
		return array(
			'data' => $data,
			'done' => count( $applications ) < $batch,
		);
	}

	/**
	 * Whether a logged email was addressed to the candidate themselves.
	 *
	 * The email log mixes audiences on one application: candidate mail
	 * (`confirmation`, `reject`, `offer`, `custom`, `booking_link`, the
	 * candidate's copy of `interview_invite`) sits alongside staff mail
	 * (`recruiter_notification`, the interviewers' copies of `interview_invite`
	 * / `interview_cancel`, `booking_confirmed_organizer`). The template label
	 * cannot decide it: `interview_invite` logs one row per recipient, so the
	 * same label is both. The recipient address can, and does so exactly.
	 *
	 * Matched against the candidate's stored address, their earlier addresses
	 * (merged duplicates', or ones staff replaced), AND the address the export was requested for, both normalised the same way identity de-duplication
	 * normalises them, so a plus-tag or a case difference still matches. When
	 * neither matches, the row is treated as somebody else's data and left out:
	 * over-disclosing a third party's address is the worse failure.
	 *
	 * @param array<string, mixed> $sent      Email log row.
	 * @param array<string, mixed> $candidate Candidate record.
	 * @param string               $requested Address the export was requested for.
	 * @return bool
	 */
	private function addressed_to_candidate( array $sent, array $candidate, $requested ) {
		$recipient = EmailIdentity::normalize( (string) ( $sent['recipient'] ?? '' ) );
		if ( '' === $recipient ) {
			return false;
		}

		$mine = array( EmailIdentity::normalize( (string) $requested ) );
		foreach ( CandidateRepository::privacy_emails( $candidate ) as $address ) {
			$mine[] = EmailIdentity::normalize( $address );
		}

		return in_array( $recipient, array_filter( $mine ), true );
	}

	/**
	 * Redact `@<team display name>` occurrences from a note body before it is
	 * exported.
	 *
	 * An @mention inserts literal "@Full Name " text into a note when a
	 * teammate is picked; that name is a third party's personal data, so, like
	 * the note author's identity, it must not ride along inside a candidate's
	 * own SAR export. Only the "@Name" insertion is replaced; a name mentioned
	 * in ordinary prose (no leading "@") is left untouched, since that is the
	 * subject's own note text, not a staff identity the plugin attached.
	 *
	 * Runs in every build: a site that once had the mention feature keeps the
	 * names in its notes. The names come from the staff roster and from the
	 * users the note itself recorded as mentioned, read straight from WordPress.
	 *
	 * `@[teammate]` is deliberately literal and untranslated: it replaces data
	 * inside an exported record, not UI copy.
	 *
	 * @param string $body     Raw note body.
	 * @param string $mentions The note's stored mention list (JSON array of user ids).
	 * @return string Body with mentions redacted.
	 */
	private function redact_teammate_names( $body, $mentions = '' ) {
		$names = MentionRedaction::roster_names();

		// Users the note recorded as mentioned count even if they have since
		// lost their staff role.
		foreach ( array_filter( array_map( 'intval', (array) json_decode( $mentions, true ) ) ) as $user_id ) {
			$user = get_userdata( $user_id );
			if ( $user ) {
				$names[] = trim( (string) $user->display_name );
			}
		}

		return MentionRedaction::redact( $body, $names );
	}
}
