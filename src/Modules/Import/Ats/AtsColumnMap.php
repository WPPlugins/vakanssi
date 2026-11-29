<?php
/**
 * Column map for importing candidates from another applicant tracking system.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Import\Ats;

use Vakanssi\Database\Repositories\CandidateRepository;
use Vakanssi\Support\EmailInput;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Which CSV column feeds which candidate field, and how one row's cells become
 * clean values. Pure apart from translation and WordPress's text sanitisers,
 * so it is unit-tested without a database.
 *
 * Two presets: `workable` (picked when the header row has the columns of
 * Workable's full export) and `generic` (column names matched against common
 * spellings). Every cell is untrusted: it loses its NUL bytes and invalid
 * UTF-8, then goes through {@see text()}, which strips tags and control
 * characters as sanitize_textarea_field() does but keeps `%xx` sequences and
 * a `<` that starts no tag (`<3`). Single-line fields are capped, and the
 * free-text parts keep their line breaks. Nothing here escapes for output:
 * the importer stores text, and every screen and the report escape on the
 * way out.
 */
final class AtsColumnMap {

	const PRESET_WORKABLE = 'workable';
	const PRESET_GENERIC  = 'generic';

	/**
	 * Longest value kept for a single-line field, in characters. The name
	 * columns hold 191 (CandidateRepository::COLUMN_LENGTHS); the rest
	 * (stage, source, ids, job title) only need to be readable.
	 */
	const MAX_SHORT = 191;

	/**
	 * Values the database stores whole or not at all, field => characters
	 * (Schema: `candidates.email` is varchar(191)). Every other single-line
	 * field is capped at {@see MAX_SHORT} or dropped with its own problem
	 * (the phone), so a longer email is the one value a write would refuse.
	 */
	const COLUMN_WIDTHS = array( 'email' => 191 );

	/**
	 * Placeholders that carry `%` and a lone `<` through WordPress's
	 * sanitisers ({@see text()}). Private-use characters, which no text
	 * needs; any already in a cell are dropped first.
	 */
	const PERCENT_MARK = "\u{E000}";
	const LESS_MARK    = "\u{E001}";

	/**
	 * Columns whose presence marks Workable's candidates CSV. All of them
	 * appear in Workable's own sample export (34 columns, 2022).
	 */
	const WORKABLE_SIGNATURE = array( 'id', 'download', 'name', 'email', 'stage', 'job', 'job_id', 'disqualified', 'created_at' );

	/**
	 * Workable's columns, lower case => field. A Workable column not listed
	 * here and not numbered (custom fields such as `1_Current Salary`) is
	 * not imported: tags have no store in the free plan, and the rest is the
	 * ATS's own bookkeeping.
	 */
	const WORKABLE_COLUMNS = array(
		'id'                      => 'external_id',
		'download'                => 'cv_file',
		'name'                    => 'name',
		'email'                   => 'email',
		'headline'                => 'notes',
		'phone'                   => 'phone',
		'address'                 => 'notes',
		'summary'                 => 'notes',
		'disqualification_reason' => 'notes',
		'social profiles'         => 'notes',
		'social_profiles'         => 'notes',
		'created_at'              => 'applied_at',
		'stage'                   => 'stage',
		'job'                     => 'job_title',
		'job_id'                  => 'job_external_id',
		'cover_letter'            => 'cover_letter',
		'education'               => 'notes',
		'experience'              => 'notes',
		'answers'                 => 'answers',
		'source'                  => 'source',
		'tags'                    => 'tags',
		'disqualified'            => 'disqualified',
		'skills'                  => 'notes',
	);

	/**
	 * Generic spellings, folded (lower case, `_` and `-` as spaces) => field.
	 */
	const ALIASES = array(
		// Not "candidate id" or "applicant id": those name the person, who
		// may have several applications in one file.
		'external_id'     => array( 'id', 'application id', 'external id' ),
		'name'            => array( 'name', 'full name', 'candidate name', 'candidate', 'applicant name', 'applicant' ),
		'first_name'      => array( 'first name', 'firstname', 'given name' ),
		'last_name'       => array( 'last name', 'lastname', 'surname', 'family name' ),
		'email'           => array( 'email', 'e mail', 'email address', 'candidate email', 'email addresses' ),
		'phone'           => array( 'phone', 'phone number', 'mobile', 'telephone', 'candidate phone number' ),
		'job_title'       => array( 'job', 'job title', 'position', 'role', 'vacancy', 'position / pool' ),
		'job_external_id' => array( 'job id', 'requisition id', 'position id' ),
		'stage'           => array( 'stage', 'status', 'pipeline stage', 'candidate job stage' ),
		'disqualified'    => array( 'disqualified', 'rejected', 'candidate disqualified' ),
		'source'          => array( 'source', 'candidate source' ),
		'applied_at'      => array( 'applied at', 'applied', 'applied on', 'date applied', 'created at', 'application date', 'candidate creation date' ),
		'notes'           => array( 'notes', 'note', 'comments', 'comment' ),
		'cover_letter'    => array( 'cover letter' ),
		'answers'         => array( 'answers', 'questions', 'application answers' ),
		'cv_file'         => array( 'cv', 'resume', 'resume / cv', 'cv file', 'resume file' ),
		'tags'            => array( 'tags', 'tag', 'labels' ),
	);

	/**
	 * Fields that can take several columns. The rest take one.
	 */
	const MULTI = array( 'notes' );

	/**
	 * The fields a column can be imported as, key => label.
	 *
	 * @return array<string, string>
	 */
	public static function fields() {
		return array(
			'external_id'     => __( 'ID in the other system', 'vakanssi' ),
			'name'            => __( 'Full name', 'vakanssi' ),
			'first_name'      => __( 'First name', 'vakanssi' ),
			'last_name'       => __( 'Last name', 'vakanssi' ),
			'email'           => __( 'Email', 'vakanssi' ),
			'phone'           => __( 'Phone', 'vakanssi' ),
			'job_title'       => __( 'Job title', 'vakanssi' ),
			'job_external_id' => __( 'Job ID in the other system', 'vakanssi' ),
			'stage'           => __( 'Stage', 'vakanssi' ),
			'disqualified'    => __( 'Disqualified (yes or no)', 'vakanssi' ),
			'source'          => __( 'Source', 'vakanssi' ),
			'applied_at'      => __( 'Date applied', 'vakanssi' ),
			'notes'           => __( 'Notes', 'vakanssi' ),
			'cover_letter'    => __( 'Cover letter', 'vakanssi' ),
			'answers'         => __( 'Application form answers', 'vakanssi' ),
			'cv_file'         => __( 'CV file name', 'vakanssi' ),
			'tags'            => __( 'Tags, separated by |', 'vakanssi' ),
		);
	}

	/**
	 * A header cell as it is kept and shown: clean text, capped.
	 *
	 * @param string $cell Header cell.
	 * @return string
	 */
	public static function header_label( $cell ) {
		return self::short( self::text( self::clean_text( (string) $cell ) ) );
	}

	/**
	 * The preset a header row calls for.
	 *
	 * @param string[] $headers Header cells.
	 * @return string
	 */
	public static function detect_preset( array $headers ) {
		$present = array();
		foreach ( $headers as $header ) {
			$present[ strtolower( trim( (string) $header ) ) ] = true;
		}
		foreach ( self::WORKABLE_SIGNATURE as $column ) {
			if ( ! isset( $present[ $column ] ) ) {
				return self::PRESET_GENERIC;
			}
		}

		return self::PRESET_WORKABLE;
	}

	/**
	 * The field each column maps to under a preset ('' = not imported).
	 *
	 * @param string[] $headers Header cells.
	 * @param string   $preset  Preset key.
	 * @return array<int, string> Column index => field key.
	 */
	public static function auto_match( array $headers, $preset ) {
		$map  = array();
		$used = array();

		foreach ( array_values( $headers ) as $index => $header ) {
			$field = self::PRESET_WORKABLE === $preset ? self::workable_field( (string) $header ) : self::generic_field( (string) $header );
			if ( '' !== $field && isset( $used[ $field ] ) && ! in_array( $field, self::MULTI, true ) ) {
				$field = '';
			}
			if ( '' !== $field ) {
				$used[ $field ] = true;
			}
			$map[ $index ] = $field;
		}

		return $map;
	}

	/**
	 * Keep only known fields in a posted map, single-value fields once.
	 *
	 * @param array<int|string, mixed> $raw   Column index => field key, untrusted.
	 * @param int                      $width Number of columns.
	 * @return array<int, string>
	 */
	public static function clean_map( array $raw, $width ) {
		$fields = self::fields();
		$map    = array_fill( 0, max( 0, (int) $width ), '' );
		$used   = array();
		foreach ( $map as $index => $unused ) {
			$field = isset( $raw[ $index ] ) && is_scalar( $raw[ $index ] ) ? (string) $raw[ $index ] : '';
			if ( ! isset( $fields[ $field ] ) || ( isset( $used[ $field ] ) && ! in_array( $field, self::MULTI, true ) ) ) {
				continue;
			}
			$used[ $field ] = true;
			$map[ $index ]  = $field;
		}

		return $map;
	}

	/**
	 * One Workable column's field.
	 *
	 * @param string $header Header cell.
	 * @return string
	 */
	private static function workable_field( $header ) {
		$key = strtolower( trim( $header ) );
		if ( isset( self::WORKABLE_COLUMNS[ $key ] ) ) {
			return self::WORKABLE_COLUMNS[ $key ];
		}

		// Custom fields arrive numbered: "1_Current Salary".
		return 1 === preg_match( '/^\d+_/', $key ) ? 'notes' : '';
	}

	/**
	 * One column's field by its generic spelling.
	 *
	 * @param string $header Header cell.
	 * @return string
	 */
	private static function generic_field( $header ) {
		$key = trim( (string) preg_replace( '/\s+/', ' ', str_replace( array( '_', '-' ), ' ', strtolower( trim( $header ) ) ) ) );
		foreach ( self::ALIASES as $field => $aliases ) {
			if ( in_array( $key, $aliases, true ) ) {
				return $field;
			}
		}

		return '';
	}

	/**
	 * Normalise one data row.
	 *
	 * Problems are codes (see {@see problem_message()}); none of them stops a
	 * row on its own except `no_identity`, a row with neither a name nor an
	 * email, which cannot be told apart from any other.
	 *
	 * @param string[]           $cells    Row cells, padded to the header width.
	 * @param array<int, string> $map      Column index => field.
	 * @param string[]           $headers  Header cells (labels for notes).
	 * @param string             $preset   Preset key.
	 * @param \DateTimeZone      $timezone Zone dates without an offset are read in.
	 * @return array{data: array<string, mixed>, problems: string[]}
	 */
	public static function normalise( array $cells, array $map, array $headers, $preset, \DateTimeZone $timezone ) {
		$cells    = array_values( $cells );
		$headers  = array_values( $headers );
		$problems = array();
		$raw      = array();
		$notes    = array();

		foreach ( $map as $index => $field ) {
			if ( '' === $field || ! isset( $cells[ $index ] ) ) {
				continue;
			}
			if ( ! self::is_utf8( (string) $cells[ $index ] ) ) {
				$problems[] = 'unreadable_characters';
			}
			$value = self::clean_text( (string) $cells[ $index ] );
			if ( 'notes' === $field ) {
				if ( '' !== trim( $value ) ) {
					$label   = isset( $headers[ $index ] ) ? self::short( (string) $headers[ $index ] ) : '';
					$notes[] = array( $label, self::multiline( $value ) );
				}
				continue;
			}
			$raw[ $field ] = $value;
		}

		$get = static function ( $field ) use ( $raw ) {
			return isset( $raw[ $field ] ) ? $raw[ $field ] : '';
		};

		$first = self::short( self::text( $get( 'first_name' ) ) );
		$last  = self::short( self::text( $get( 'last_name' ) ) );
		if ( '' === $first && '' === $last ) {
			$split = self::split_name( self::text( $get( 'name' ) ) );
			$first = self::short( $split['first'] );
			$last  = self::short( $split['last'] );
		}

		$email_raw = trim( $get( 'email' ) );
		$email     = self::email( $email_raw );
		$refused   = '';
		if ( null === $email ) {
			$email      = '';
			$refused    = self::short( self::text( $email_raw ) );
			$problems[] = 'email_refused';
		}
		if ( self::length( $email ) > self::COLUMN_WIDTHS['email'] ) {
			$problems[] = 'too_long_for_column';
		}
		if ( '' === $first && '' === $last && '' === $email ) {
			$problems[] = 'no_identity';
		}

		$phone = self::text( $get( 'phone' ) );
		if ( self::length( $phone ) > CandidateRepository::REFUSED_LENGTHS['phone'] ) {
			$phone      = '';
			$problems[] = 'phone_too_long';
		}

		$disqualified = self::disqualified( $get( 'disqualified' ) );
		if ( null === $disqualified ) {
			$disqualified = false;
			$problems[]   = 'disqualified_unclear';
		}

		$applied = self::parse_date( $get( 'applied_at' ), $timezone );
		if ( null === $applied ) {
			$applied    = '';
			$problems[] = 'date_unreadable';
		}

		$source_original = self::short( self::text( $get( 'source' ) ) );

		$tags = array();
		foreach ( explode( '|', $get( 'tags' ) ) as $tag ) {
			$tag = self::short( self::text( $tag ) );
			if ( '' !== $tag && ! in_array( $tag, $tags, true ) ) {
				$tags[] = $tag;
			}
		}

		return array(
			'data'     => array(
				'external_id'     => self::short( self::text( $get( 'external_id' ) ) ),
				'first_name'      => $first,
				'last_name'       => $last,
				'email'           => $email,
				'email_refused'   => $refused,
				'phone'           => $phone,
				'job_title'       => self::short( self::text( $get( 'job_title' ) ) ),
				'job_external_id' => self::short( self::text( $get( 'job_external_id' ) ) ),
				'stage'           => self::short( self::text( $get( 'stage' ) ) ),
				'disqualified'    => $disqualified,
				'source'          => self::source_for( $source_original, $preset ),
				'source_original' => $source_original,
				'applied_at'      => $applied,
				'applied_raw'     => trim( $get( 'applied_at' ) ),
				'notes'           => $notes,
				'cover_letter'    => self::multiline( $get( 'cover_letter' ) ),
				'answers'         => self::multiline( $get( 'answers' ) ),
				'cv_file'         => self::short( self::text( $get( 'cv_file' ) ) ),
				// The name as the cell holds it, for finding the file in a zip:
				// the display value above collapses spaces, strips tags and is cut
				// short, none of which a file name went through. Never printed.
				'cv_file_raw'     => trim( (string) preg_replace( '/[\x00-\x1F\x7F]/', '', $get( 'cv_file' ) ) ),
				'tags'            => $tags,
			),
			'problems' => array_values( array_unique( $problems ) ),
		);
	}

	/**
	 * An address usable as identity, '' when blank, null when it is refused.
	 *
	 * The post-free twin of AbstractSource::importable_email(): an address
	 * that sanitising would alter is not used as identity at all, because the
	 * altered address can belong to someone else and would merge two people.
	 * The caller keeps the refused value on the application instead.
	 *
	 * @param string $raw Untrusted address.
	 * @return string|null
	 */
	public static function email( $raw ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return '';
		}

		return EmailInput::validated( $raw );
	}

	/**
	 * Read a yes/no cell. Null when it is neither.
	 *
	 * @param string $raw Cell.
	 * @return bool|null
	 */
	public static function disqualified( $raw ) {
		$value = strtolower( trim( (string) $raw ) );
		if ( in_array( $value, array( 'true', 'yes', '1', 'y' ), true ) ) {
			return true;
		}
		if ( in_array( $value, array( '', 'false', 'no', '0', 'n' ), true ) ) {
			return false;
		}

		return null;
	}

	/**
	 * A date cell as a UTC `Y-m-d H:i:s`: '' when blank, null when unreadable.
	 *
	 * Only unambiguous shapes are read: `2022-03-25`, `2022-03-25 03:47[:23]`
	 * and the ISO form with `T` and an optional `Z` or offset. A stated
	 * offset wins over `$timezone`. A slashed date is refused rather than
	 * guessed, because `03/04/2022` is March in one country and April in
	 * another.
	 *
	 * @param string        $raw      Cell.
	 * @param \DateTimeZone $timezone Zone for dates without an offset.
	 * @return string|null
	 */
	public static function parse_date( $raw, \DateTimeZone $timezone ) {
		$raw = trim( (string) $raw );
		if ( '' === $raw ) {
			return '';
		}
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?)?\s*(Z|[+-]\d{2}:?\d{2})?$/i', $raw, $m ) ) {
			return null;
		}
		if ( ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return null;
		}

		$hour   = isset( $m[4] ) && '' !== $m[4] ? (int) $m[4] : 0;
		$minute = isset( $m[5] ) && '' !== $m[5] ? (int) $m[5] : 0;
		$second = isset( $m[6] ) && '' !== $m[6] ? (int) $m[6] : 0;
		if ( $hour > 23 || $minute > 59 || $second > 59 ) {
			return null;
		}

		try {
			$zone = $timezone;
			if ( isset( $m[7] ) && '' !== $m[7] ) {
				$zone = self::offset_zone( $m[7] );
				if ( null === $zone ) {
					return null;
				}
			}
			$date = new \DateTimeImmutable( sprintf( '%04d-%02d-%02d %02d:%02d:%02d', (int) $m[1], (int) $m[2], (int) $m[3], $hour, $minute, $second ), $zone );
		} catch ( \Throwable $e ) {
			return null;
		}

		return $date->setTimezone( new \DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * The zone of a stated offset, or null for one no place uses.
	 *
	 * Checked here because PHP does not agree with itself: PHP 8 reads
	 * `+25:00` as a 25-hour offset and shifts the date, PHP 7.4 refuses
	 * some offsets PHP 8 takes. Real offsets run from -12:00 to +14:00.
	 *
	 * @param string $offset `Z`, `+hh:mm`, `+hhmm` (or with `-`).
	 * @return \DateTimeZone|null
	 */
	private static function offset_zone( $offset ) {
		if ( 'Z' === strtoupper( $offset ) ) {
			return new \DateTimeZone( 'UTC' );
		}
		if ( 1 !== preg_match( '/^([+-])(\d{2}):?(\d{2})$/', $offset, $p ) ) {
			return null;
		}
		$hours   = (int) $p[2];
		$minutes = (int) $p[3];
		$total   = $hours * 60 + $minutes;
		if ( $minutes > 59 || ( '+' === $p[1] ? $total > 14 * 60 : $total > 12 * 60 ) ) {
			return null;
		}

		return new \DateTimeZone( sprintf( '%s%02d:%02d', $p[1], $hours, $minutes ) );
	}

	/**
	 * The stored `applications.source` for a source cell: this site's own
	 * value for LinkedIn and Indeed, else the preset's key. The original
	 * value goes on the application payload.
	 *
	 * @param string $raw    Source cell.
	 * @param string $preset Preset key.
	 * @return string
	 */
	public static function source_for( $raw, $preset ) {
		$host = strtolower( trim( (string) $raw ) );
		$host = (string) preg_replace( '#^(?:https?://)?(?:www\.)?#', '', $host );
		$host = rtrim( $host, '/' );
		$map  = array(
			'linkedin.com' => 'linkedin',
			'linkedin'     => 'linkedin',
			'indeed.com'   => 'indeed',
			'indeed'       => 'indeed',
		);
		if ( isset( $map[ $host ] ) ) {
			return $map[ $host ];
		}

		return self::PRESET_WORKABLE === $preset ? 'workable' : 'csv';
	}

	/**
	 * The name of the system a preset reads, for people.
	 *
	 * @param string $preset Preset key.
	 * @return string
	 */
	public static function system_name( $preset ) {
		return self::PRESET_WORKABLE === $preset ? 'Workable' : 'CSV';
	}

	/**
	 * The body of the one note an imported application gets, or '' when the
	 * row carried nothing worth a note.
	 *
	 * @param array<string, mixed> $data   Normalised row data.
	 * @param string               $preset Preset key.
	 * @return string
	 */
	public static function note_body( array $data, $preset ) {
		$system = self::system_name( $preset );
		$parts  = array();

		foreach ( isset( $data['notes'] ) ? (array) $data['notes'] : array() as $note ) {
			$parts[] = ( '' !== (string) $note[0] ? $note[0] . ': ' : '' ) . $note[1];
		}
		if ( ! empty( $data['cover_letter'] ) ) {
			$parts[] = __( 'Cover letter', 'vakanssi' ) . ': ' . $data['cover_letter'];
		}
		if ( ! empty( $data['answers'] ) ) {
			$parts[] = __( 'Application form answers', 'vakanssi' ) . ': ' . $data['answers'];
		}
		if ( ! empty( $data['stage'] ) ) {
			$parts[] = sprintf(
				/* translators: 1: name of the other system, e.g. "Workable", 2: stage name there. */
				__( 'Stage in %1$s: %2$s', 'vakanssi' ),
				$system,
				$data['stage']
			) . ( ! empty( $data['disqualified'] ) ? ' ' . __( '(disqualified)', 'vakanssi' ) : '' );
		} elseif ( ! empty( $data['disqualified'] ) ) {
			/* translators: %s: name of the other system, e.g. "Workable". */
			$parts[] = sprintf( __( 'Disqualified in %s.', 'vakanssi' ), $system );
		}

		if ( array() === $parts ) {
			return '';
		}

		/* translators: %s: name of the other system, e.g. "Workable" or "CSV". */
		return sprintf( __( 'Imported from %s:', 'vakanssi' ), $system ) . "\n\n" . implode( "\n\n", $parts );
	}

	/**
	 * What a problem code means, for the report and the screen.
	 *
	 * @param string $code Problem code.
	 * @return string
	 */
	public static function problem_message( $code ) {
		$messages = array(
			'no_identity'           => __( 'No name and no email, so the row cannot be told apart from others.', 'vakanssi' ),
			'email_refused'         => __( 'The email address is not valid as written. Imported without it, as a separate person; the address is kept on the application.', 'vakanssi' ),
			'phone_too_long'        => __( 'The phone number is longer than 64 characters. Imported without it.', 'vakanssi' ),
			'disqualified_unclear'  => __( 'The disqualified value is not yes or no. Read as not disqualified.', 'vakanssi' ),
			'date_unreadable'       => __( 'The date was not understood (use a format like 2024-03-25), so the import date is used.', 'vakanssi' ),
			'too_long_for_column'   => __( 'The email address is longer than 191 characters, which the database cannot store.', 'vakanssi' ),
			'unreadable_characters' => __( 'Some characters could not be read and were replaced.', 'vakanssi' ),
		);

		return isset( $messages[ $code ] ) ? $messages[ $code ] : $code;
	}

	/**
	 * Split a full name into first and last on whitespace.
	 *
	 * @param string $name Full name.
	 * @return array{first: string, last: string}
	 */
	private static function split_name( $name ) {
		$parts = preg_split( '/\s+/u', trim( (string) $name ) );
		$parts = is_array( $parts ) ? array_values( array_filter( $parts, 'strlen' ) ) : array();
		$first = array() !== $parts ? (string) array_shift( $parts ) : '';

		return array(
			'first' => $first,
			'last'  => implode( ' ', $parts ),
		);
	}

	/**
	 * A cell without NUL bytes and with invalid UTF-8 replaced, so later
	 * sanitisers (which empty an invalid string) keep the readable rest.
	 *
	 * @param string $value Cell.
	 * @return string
	 */
	private static function clean_text( $value ) {
		$value = str_replace( "\0", '', $value );
		if ( ! self::is_utf8( $value ) ) {
			if ( function_exists( 'mb_scrub' ) ) {
				$value = mb_scrub( $value, 'UTF-8' );
			} elseif ( function_exists( 'mb_convert_encoding' ) ) {
				$value = (string) mb_convert_encoding( $value, 'UTF-8', 'UTF-8' );
			} else {
				$value = (string) preg_replace( '/[\x80-\xFF]/', '?', $value );
			}
		}

		return $value;
	}

	/**
	 * Whether bytes are valid UTF-8 (mbstring is optional, PCRE is not).
	 *
	 * @param string $value Bytes.
	 * @return bool
	 */
	public static function is_utf8( $value ) {
		if ( function_exists( 'mb_check_encoding' ) ) {
			return mb_check_encoding( (string) $value, 'UTF-8' );
		}

		return 1 === preg_match( '//u', (string) $value );
	}

	/**
	 * A cell as stored text: the one sanitiser every cell goes through.
	 *
	 * Control characters go first. Then tags go as sanitize_textarea_field()
	 * removes them, but what it would also eat is kept: a `%xx` sequence
	 * ("50%ab", an address with `%20`) and a `<` not followed by a letter,
	 * `/`, `!` or `?` ("I <3 Rust"), which starts no tag. Both are swapped
	 * for placeholders around the core call and put back after. Putting a
	 * `<` back can rebuild a tag the core call took apart (`<<i>img ...>`
	 * becomes `<img ...>` once `<i>` is gone), so the result is checked as a
	 * whole: if a `<` in it is followed by a letter, `/`, `!` or `?`
	 * anywhere, it is dropped and the plain core call on the input is used
	 * instead (core output never holds a tag). A value that is a single web
	 * address goes through esc_url_raw() instead.
	 *
	 * @param string $value     Clean cell (NUL-free, valid UTF-8).
	 * @param bool   $multiline Whether line breaks are kept.
	 * @return string
	 */
	public static function text( $value, $multiline = false ) {
		$value = str_replace( array( self::PERCENT_MARK, self::LESS_MARK ), '', (string) $value );
		$value = (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value );
		$value = str_replace( array( "\r\n", "\r" ), "\n", $value );
		if ( 1 === preg_match( '#^\s*https?://\S+\s*$#i', $value ) ) {
			return esc_url_raw( trim( $value ) );
		}

		$plain = $value;
		$value = str_replace( '%', self::PERCENT_MARK, $value );
		$value = (string) preg_replace( '#<(?![a-zA-Z/!?])#', self::LESS_MARK, $value );
		$value = $multiline ? sanitize_textarea_field( $value ) : sanitize_text_field( $value );
		$value = trim( str_replace( array( self::PERCENT_MARK, self::LESS_MARK ), array( '%', '<' ), $value ) );

		if ( 1 === preg_match( '#<[a-zA-Z/!?]#', $value ) ) {
			return $multiline ? sanitize_textarea_field( $plain ) : sanitize_text_field( $plain );
		}

		return $value;
	}

	/**
	 * A free-text value, line breaks kept.
	 *
	 * @param string $value Clean cell.
	 * @return string
	 */
	private static function multiline( $value ) {
		return self::text( $value, true );
	}

	/**
	 * A single-line value capped at {@see MAX_SHORT} characters.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	private static function short( $value ) {
		$value = trim( (string) $value );
		if ( self::length( $value ) <= self::MAX_SHORT ) {
			return $value;
		}

		return function_exists( 'mb_substr' ) ? trim( mb_substr( $value, 0, self::MAX_SHORT, 'UTF-8' ) ) : trim( substr( $value, 0, self::MAX_SHORT ) );
	}

	/**
	 * Character length.
	 *
	 * @param string $value Value.
	 * @return int
	 */
	private static function length( $value ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( (string) $value, 'UTF-8' ) : strlen( (string) $value );
	}
}
