<?php
/**
 * Applicant records kept in plugin tables the exporter has no section for.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Privacy;

use Vakanssi\Database\Repositories\CandidateRepository;
use Vakanssi\Database\Schema;
use Vakanssi\Modules\Intake\CaptureService;
use Vakanssi\Support\EmailIdentity;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Exports, erases and expires applicant rows that a site can hold in plugin
 * tables this copy of the plugin does not create.
 *
 * A site keeps every table it ever had, with the rows in it, whichever copy of
 * the plugin it runs now. Those rows are still the applicant's personal data:
 * a subject-access request must disclose them, an erasure request must remove
 * them, and the retention purge must expire them. This class does that by
 * table and column name only, from the small registry below, and only when the
 * table physically exists ({@see Schema::table_exists()}). A site that never
 * had these tables runs no query here at all.
 *
 * Disclosure is an allowlist: only the columns listed are exported, so a
 * staff member's identity, an internal id or a stored URL never reaches the
 * applicant's copy. Field names are the column or meta key names made
 * readable, and values are exported as stored.
 *
 * Rows that hang off an application need no erase code here: the application
 * cascade ({@see PersonalDataCategories::application_tables()}) already deletes
 * them when the application is deleted or anonymised.
 */
final class AdditionalRecords {

	/**
	 * Export group id.
	 */
	const EXPORT_GROUP = 'vakanssi_additional';

	/**
	 * Hours a stored copy of an applicant's details is kept in a
	 * {@see COPY_TABLES} table before {@see clear_old_copies()} clears it.
	 */
	const COPY_HOLD_HOURS = 24;

	/**
	 * Tables whose rows hang off one applicant: logical table name => the
	 * column linking a row to the application or the candidate, and the
	 * columns exported to the applicant.
	 *
	 * @var array<string, array{link: string, columns: string[]}>
	 */
	const LINKED_TABLES = array(
		'evaluations'    => array(
			'link'    => 'application_id',
			'columns' => array( 'created_at', 'recommendation', 'scores', 'comment' ),
		),
		'candidate_tags' => array(
			'link'    => 'candidate_id',
			'columns' => array( 'tag', 'created_at' ),
		),
	);

	/**
	 * Tables whose rows carry a copy of an applicant's details inside a text
	 * column, with no id linking them to the applicant: logical table name =>
	 * the column holding the copy, and the row's creation time column. Each
	 * table has an `id` primary key, which {@see clear_copies()} updates by.
	 *
	 * These copies are cleared, never exported. Each is the site's own
	 * outbound copy of application details the export already discloses from
	 * their source tables, and the same row stores the destination address,
	 * which can carry a credential that must not reach the applicant.
	 *
	 * @var array<string, array{column: string, created: string}>
	 */
	const COPY_TABLES = array(
		'webhook_deliveries' => array(
			'column'  => 'payload',
			'created' => 'created_at',
		),
	);

	/**
	 * `application_meta` keys the exporter already shows on the application
	 * itself, so they are not repeated here.
	 *
	 * @var string[]
	 */
	const SHOWN_META = array( 'cover_letter', 'linkedin_url' );

	/**
	 * Translated field names for the columns and meta keys this class knows,
	 * from the plugin's existing vocabulary. Anything else is named by its
	 * key made readable ({@see field_name()}).
	 *
	 * @return array<string, string>
	 */
	private static function labels() {
		return array(
			'created_at'        => __( 'Date', 'vakanssi' ),
			'comment'           => __( 'Comment', 'vakanssi' ),
			'recommendation'    => __( 'Recommendation', 'vakanssi' ),
			'scores'            => __( 'Scores', 'vakanssi' ),
			'tag'               => __( 'Tags', 'vakanssi' ),
			'country'           => __( 'Country', 'vakanssi' ),
			'first_viewed_at'   => __( 'First viewed by the hiring team', 'vakanssi' ),
			// CaptureService::SUBMITTED_DETAILS_KEY.
			'submitted_details' => __( 'Submitted details', 'vakanssi' ),
		);
	}

	/**
	 * The linked tables this class handles.
	 *
	 * @return array<string, array{link: string, columns: string[]}>
	 */
	public static function linked_tables() {
		$tables = self::LINKED_TABLES;
		return $tables;
	}

	/**
	 * The copy tables this class handles.
	 *
	 * @return array<string, array{column: string, created: string}>
	 */
	public static function copy_tables() {
		$tables = self::COPY_TABLES;
		return $tables;
	}

	/**
	 * `application_meta` keys some other part of the export already shows.
	 *
	 * @return string[]
	 */
	public static function shown_meta_keys() {
		$keys = self::SHOWN_META;
		return $keys;
	}

	/**
	 * Export items for one page of a candidate's personal-data export.
	 *
	 * Candidate-linked rows are emitted on the first page only, like the
	 * profile; application-linked rows and extra meta on the page that
	 * exports their application.
	 *
	 * @param int                               $candidate_id Candidate id.
	 * @param array<int, array<string, mixed>>  $applications This page's application rows.
	 * @param array<int, array<string, string>> $meta_by_app  Application id => meta key => value.
	 * @param bool                              $first_page   Whether this is page 1.
	 * @return array<int, array{group_id: string, group_label: string, item_id: string, data: array<int, array{name: string, value: string}>}>
	 */
	public function export_items( $candidate_id, array $applications, array $meta_by_app, $first_page ) {
		$items   = array();
		$app_ids = array();
		$titles  = array();
		foreach ( $applications as $application ) {
			$app_id            = (int) $application['id'];
			$app_ids[]         = $app_id;
			$titles[ $app_id ] = isset( $application['job_title'] ) ? (string) $application['job_title'] : '';
		}

		foreach ( self::linked_tables() as $table => $definition ) {
			// A candidate's own rows go out once, with the profile; an
			// application's rows on the page that exports the application.
			$by_candidate = 'candidate_id' === $definition['link'];
			if ( $by_candidate && ! $first_page ) {
				continue;
			}

			$rows = $this->linked_rows( $table, $definition, $by_candidate ? array( (int) $candidate_id ) : $app_ids );
			foreach ( $rows as $row ) {
				$data = array();
				if ( ! $by_candidate ) {
					$data[] = $this->position( $titles, (int) $row[ $definition['link'] ] );
				}
				foreach ( $definition['columns'] as $column ) {
					$value = isset( $row[ $column ] ) ? self::readable( $row[ $column ] ) : '';
					if ( '_at' === substr( $column, -3 ) ) {
						$value = PrivacyExporter::utc( $value );
					}
					if ( '' !== $value ) {
						$data[] = array(
							'name'  => self::field_name( $column ),
							'value' => $value,
						);
					}
				}
				if ( array() === $data || ( ! $by_candidate && 1 === count( $data ) ) ) {
					continue;
				}

				$items[] = $this->item( $table . '-' . (int) $row['id'], $data );
			}
		}

		// What merges did not keep (Merged details), once, with the profile.
		$row = $first_page ? ( new CandidateRepository() )->find( (int) $candidate_id ) : null;
		foreach ( self::merged_details( $row ? $row : array() ) as $n => $entry ) {
			$data = array(
				array(
					'name'  => __( 'Merged details', 'vakanssi' ),
					/* translators: %s: date and time of the merge, UTC. */
					'value' => sprintf( __( 'Merged on %s', 'vakanssi' ), $entry['at'] ),
				),
			);
			foreach ( $entry['fields'] as $label => $value ) {
				$data[] = array(
					'name'  => $label,
					'value' => $value,
				);
			}
			$items[] = $this->item( 'merged-' . (int) $candidate_id . '-' . $n, $data );
		}

		$shown = self::shown_meta_keys();
		foreach ( $app_ids as $app_id ) {
			$data = array();
			foreach ( ( isset( $meta_by_app[ $app_id ] ) ? (array) $meta_by_app[ $app_id ] : array() ) as $key => $value ) {
				$key = (string) $key;
				// Shown elsewhere in the export, or an internal flag (a
				// leading underscore, as in WordPress's own hidden meta).
				if ( in_array( $key, $shown, true ) || '_' === substr( $key, 0, 1 ) ) {
					continue;
				}
				$text = self::readable( $value );
				if ( CaptureService::SUBMITTED_DETAILS_KEY === $key ) {
					// The details typed in with this application that differ
					// from the stored ones, in the drawer's own words.
					$text = CaptureService::submitted_details_note( $value );
				}
				if ( '_at' === substr( $key, -3 ) ) {
					// A stored timestamp (first_viewed_at): UTC, like every
					// other date in the export.
					$text = PrivacyExporter::utc( $text );
				}
				$pair = self::meta_pair( $key, $text, self::is_answer_list( $value ) );
				if ( null !== $pair ) {
					$data[] = $pair;
				}
			}
			if ( array() === $data ) {
				continue;
			}

			array_unshift( $data, $this->position( $titles, $app_id ) );
			$items[] = $this->item( 'meta-' . $app_id, $data );
		}

		return $items;
	}

	/**
	 * Remove a candidate's rows from the candidate-linked tables, and clear
	 * every stored copy of their details from the copy tables.
	 *
	 * Idempotent, so the eraser can run it on every page of a request.
	 *
	 * @param int    $candidate_id Candidate id.
	 * @param string $email        The candidate's stored email address; '' skips the copy tables.
	 * @return bool False when any delete or update failed.
	 */
	public function clear_candidate( $candidate_id, $email ) {
		global $wpdb;

		// The Merged details record holds the person's own earlier values.
		$repo = new CandidateRepository();
		$ok   = ! $repo->find( (int) $candidate_id ) || $repo->set_meta( (int) $candidate_id, array( CandidateRepository::MERGED_DETAILS_KEY => '' ) );

		foreach ( self::linked_tables() as $table => $definition ) {
			if ( 'candidate_id' !== $definition['link'] || ! Schema::table_exists( $table ) ) {
				continue;
			}
			$result = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- deletes one candidate's rows from a custom plugin table named in LINKED_TABLES; no WordPress API writes plugin tables, and a write has nothing to cache.
				$wpdb->prepare( 'DELETE FROM %i WHERE %i = %d', array( vakanssi_table( $table ), 'candidate_id', (int) $candidate_id ) )
			);
			if ( false === $result ) {
				$ok = false;
			}
		}

		$email = (string) $email;
		if ( '' === $email ) {
			return $ok;
		}

		foreach ( self::copy_tables() as $table => $definition ) {
			if ( ! Schema::table_exists( $table ) ) {
				continue;
			}
			if ( ! $this->clear_copies( vakanssi_table( $table ), $definition['column'], $email ) ) {
				$ok = false;
			}
		}

		return $ok;
	}

	/**
	 * Clear one copy table's stored copies that hold this exact address.
	 * `LIKE` finds the rows that contain it, then
	 * {@see EmailIdentity::appears_in()} keeps only the exact address, so
	 * erasing `ann@company.com` leaves a copy for `joann@company.com` alone.
	 *
	 * @param string $table  Full table name.
	 * @param string $column Column holding the copy.
	 * @param string $email  The address being erased.
	 * @return bool False when a read or update failed.
	 */
	private function clear_copies( $table, $column, $email ) {
		global $wpdb;

		$rows = $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- finds stored copies of one applicant's details in a custom plugin table named in COPY_TABLES; no WordPress API reads plugin tables, and the rows are read once, just before the write below, so caching them would be wrong.
			$wpdb->prepare(
				'SELECT id, %i AS copy_value FROM %i WHERE %i IS NOT NULL AND %i LIKE %s',
				array( $column, $table, $column, $column, '%' . $wpdb->esc_like( EmailIdentity::like_fragment( $email ) ) . '%' )
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			return false;
		}

		$ids = array();
		foreach ( $rows as $row ) {
			if ( EmailIdentity::appears_in( (string) $row['copy_value'], $email ) ) {
				$ids[] = (int) $row['id'];
			}
		}

		foreach ( array_chunk( $ids, 500 ) as $chunk ) {
			$result = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- clears stored copies of one applicant's details in a custom plugin table named in COPY_TABLES; no WordPress API writes plugin tables, and a write has nothing to cache.
				$wpdb->prepare(
					'UPDATE %i SET %i = NULL WHERE %i IS NOT NULL AND id IN (' . implode( ', ', array_fill( 0, count( $chunk ), '%d' ) ) . ')',
					array_merge( array( $table, $column, $column ), $chunk )
				)
			);
			if ( false === $result ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Clear every stored copy older than {@see COPY_HOLD_HOURS}. Nothing in
	 * this copy of the plugin reads those copies, so they are only kept long
	 * enough to survive a short switch between plugin copies. Once a retention
	 * run.
	 *
	 * @param string|null $now_gmt Current GMT datetime (`Y-m-d H:i:s`); defaults to now.
	 * @return void
	 */
	public function clear_old_copies( $now_gmt = null ) {
		global $wpdb;

		$now    = null !== $now_gmt ? strtotime( (string) $now_gmt . ' UTC' ) : time();
		$now    = $now ? $now : time();
		$cutoff = gmdate( 'Y-m-d H:i:s', $now - self::COPY_HOLD_HOURS * HOUR_IN_SECONDS );

		foreach ( self::copy_tables() as $table => $definition ) {
			if ( ! Schema::table_exists( $table ) ) {
				continue;
			}
			$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- clears aged copies of applicant details in a custom plugin table named in COPY_TABLES; no WordPress API writes plugin tables, and a write has nothing to cache.
				$wpdb->prepare(
					'UPDATE %i SET %i = NULL WHERE %i IS NOT NULL AND %i < %s',
					array( vakanssi_table( $table ), $definition['column'], $definition['column'], $definition['created'], $cutoff )
				)
			);
		}
	}

	/**
	 * Rows of one linked table for a set of ids, ordered by id.
	 *
	 * @param string                                 $table      Logical table name.
	 * @param array{link: string, columns: string[]} $definition Its registry entry.
	 * @param int[]                                  $ids        Candidate or application ids.
	 * @return array<int, array<string, mixed>>
	 */
	private function linked_rows( $table, array $definition, array $ids ) {
		global $wpdb;

		$ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
		if ( array() === $ids || ! Schema::table_exists( $table ) ) {
			return array();
		}

		$columns = array_values( array_unique( array_merge( array( 'id', $definition['link'] ), $definition['columns'] ) ) );

		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- reads one applicant's rows from a custom plugin table named in LINKED_TABLES; no WordPress API reads plugin tables, and this result is not cached because it must be fresh for this export.
			$wpdb->prepare(
				'SELECT ' . implode( ', ', array_fill( 0, count( $columns ), '%i' ) ) . ' FROM %i WHERE %i IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY %i ASC',
				array_merge( $columns, array( vakanssi_table( $table ), $definition['link'] ), $ids, array( 'id' ) )
			),
			ARRAY_A
		);
	}

	/**
	 * The "Position" pair naming the application a row belongs to.
	 *
	 * @param array<int, string> $titles Application id => job title.
	 * @param int                $app_id Application id.
	 * @return array{name: string, value: string}
	 */
	private function position( array $titles, $app_id ) {
		return array(
			'name'  => __( 'Position', 'vakanssi' ),
			'value' => isset( $titles[ $app_id ] ) ? $titles[ $app_id ] : '',
		);
	}

	/**
	 * A candidate's Merged details record, readable: each merge's UTC time and
	 * the duplicate's differing values, by field label. Shared by the export
	 * and the candidate profile, so both say the same thing.
	 *
	 * @param array<string, mixed> $row Candidate row.
	 * @return array<int, array{at: string, fields: array<string, string>}>
	 */
	public static function merged_details( array $row ) {
		$labels  = array(
			'first_name'   => __( 'First name', 'vakanssi' ),
			'last_name'    => __( 'Last name', 'vakanssi' ),
			'phone'        => __( 'Phone', 'vakanssi' ),
			'location'     => __( 'Location', 'vakanssi' ),
			'linkedin_url' => __( 'LinkedIn', 'vakanssi' ),
			'country'      => __( 'Country', 'vakanssi' ),
			'website'      => __( 'Website', 'vakanssi' ),
			'headline'     => __( 'Headline', 'vakanssi' ),
			'note'         => __( 'Recruiter note', 'vakanssi' ),
		);
		$decoded = json_decode( (string) ( $row['meta'] ?? '' ), true );
		$entries = is_array( $decoded ) && is_array( $decoded[ CandidateRepository::MERGED_DETAILS_KEY ] ?? null ) ? $decoded[ CandidateRepository::MERGED_DETAILS_KEY ] : array();
		$out     = array();
		foreach ( $entries as $entry ) {
			$fields = array();
			foreach ( (array) ( is_array( $entry ) ? ( $entry['fields'] ?? array() ) : array() ) as $key => $value ) {
				if ( isset( $labels[ $key ] ) && is_scalar( $value ) && '' !== (string) $value ) {
					$fields[ $labels[ $key ] ] = (string) $value;
				}
			}
			if ( array() !== $fields ) {
				$out[] = array(
					'at'     => PrivacyExporter::utc( (string) ( $entry['at'] ?? '' ) ),
					'fields' => $fields,
				);
			}
		}

		return $out;
	}

	/**
	 * One export item in this class's group.
	 *
	 * @param string                                         $suffix Item id suffix.
	 * @param array<int, array{name: string, value: string}> $data Name/value pairs.
	 * @return array{group_id: string, group_label: string, item_id: string, data: array<int, array{name: string, value: string}>}
	 */
	private function item( $suffix, array $data ) {
		return array(
			'group_id'    => self::EXPORT_GROUP,
			'group_label' => __( 'Additional application data', 'vakanssi' ),
			'item_id'     => 'vakanssi-additional-' . $suffix,
			'data'        => $data,
		);
	}

	/**
	 * One meta row as a name/value pair, or null when it is not exported.
	 *
	 * @param string $key     Meta key.
	 * @param string $value   Readable value.
	 * @param bool   $answers Whether the stored value is a list of questions and answers.
	 * @return array{name: string, value: string}|null
	 */
	private static function meta_pair( $key, $value, $answers = false ) {
		if ( '' === $value ) {
			return null;
		}

		// A list of questions and answers is named by what it is, so the
		// field name is translated rather than a stored key.
		$name = $answers ? __( 'Answers given on the application form', 'vakanssi' ) : self::field_name( $key );

		return array(
			'name'  => $name,
			'value' => $value,
		);
	}

	/**
	 * A column or meta key as a field name: a translated label when
	 * {@see labels()} has one, else the key made readable (`some_key` reads
	 * "Some key").
	 *
	 * @param string $key Column or meta key.
	 * @return string
	 */
	private static function field_name( $key ) {
		$labels = self::labels();
		if ( isset( $labels[ $key ] ) ) {
			return $labels[ $key ];
		}

		return ucfirst( trim( str_replace( '_', ' ', (string) $key ) ) );
	}

	/**
	 * A stored value as text. JSON objects and lists are flattened to
	 * `key: value` text, so the applicant reads their data rather than markup.
	 *
	 * @param mixed $value Stored value.
	 * @return string
	 */
	private static function readable( $value ) {
		if ( null === $value || ! is_scalar( $value ) ) {
			return '';
		}

		$value = trim( (string) $value );
		if ( '' === $value || ( '[' !== $value[0] && '{' !== $value[0] ) ) {
			return $value;
		}

		$decoded = json_decode( $value, true );

		return is_array( $decoded ) ? self::flatten( $decoded ) : $value;
	}

	/**
	 * Flatten a decoded JSON value to readable text.
	 *
	 * @param array<mixed> $data Decoded value.
	 * @return string
	 */
	private static function flatten( array $data ) {
		$parts = array();
		$list  = array_keys( $data ) === range( 0, count( $data ) - 1 );

		foreach ( $data as $key => $item ) {
			if ( is_array( $item ) && isset( $item['label'], $item['answer'] ) && is_scalar( $item['label'] ) && is_scalar( $item['answer'] ) ) {
				// A question and its answer: "Question: answer", with a yes/no
				// answer in the words the form showed.
				$text = (string) $item['label'] . ': ' . self::answer( $item );
			} elseif ( is_array( $item ) ) {
				$text = self::flatten( $item );
				$text = $list ? $text : '(' . $text . ')';
			} elseif ( is_bool( $item ) ) {
				$text = $item ? 'true' : 'false';
			} elseif ( is_scalar( $item ) ) {
				$text = (string) $item;
			} else {
				continue;
			}

			if ( '' === $text ) {
				continue;
			}
			$parts[] = $list ? $text : $key . ': ' . $text;
		}

		return implode( $list ? '; ' : ', ', $parts );
	}

	/**
	 * Whether a stored value is a JSON list whose every item is a question and
	 * its answer (the shape {@see flatten()} renders as "Question: answer").
	 *
	 * @param mixed $value Stored value.
	 * @return bool
	 */
	private static function is_answer_list( $value ) {
		if ( ! is_string( $value ) || '[' !== substr( ltrim( $value ), 0, 1 ) ) {
			return false;
		}

		$decoded = json_decode( $value, true );
		if ( ! is_array( $decoded ) || array() === $decoded || array_keys( $decoded ) !== range( 0, count( $decoded ) - 1 ) ) {
			return false;
		}
		foreach ( $decoded as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['label'], $item['answer'] ) || ! is_scalar( $item['label'] ) || ! is_scalar( $item['answer'] ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * An answer as text. A `yes_no` answer is stored as the literal `yes` or
	 * `no`, and is shown as the translated Yes or No the form displayed.
	 *
	 * @param array<string, mixed> $item Question and answer.
	 * @return string
	 */
	private static function answer( array $item ) {
		$answer = (string) $item['answer'];
		if ( 'yes_no' !== ( isset( $item['type'] ) && is_scalar( $item['type'] ) ? (string) $item['type'] : '' ) ) {
			return $answer;
		}
		if ( 'yes' === $answer ) {
			return __( 'Yes', 'vakanssi' );
		}

		return 'no' === $answer ? __( 'No', 'vakanssi' ) : $answer;
	}
}
