<?php
/**
 * Replaces "@Display Name" mentions of teammates in note bodies.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Privacy;

use Vakanssi\Database\Repositories\NoteRepository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A note body can hold literal "@Full Name " text left by an @mention. The name
 * is a third party's personal data, so two places replace it with a neutral
 * placeholder: the personal-data exporter, and the removal of a teammate (while
 * the display name can still be read, which is the only moment it can be).
 *
 * Only the text an @mention inserts is matched: "@" at the start of the note or
 * after a space, bracket or similar. Hand-edited forms such as `x.@Name` or a
 * Hebrew prefix glued to "@" are not redacted (the picker never produces them).
 */
final class MentionRedaction {

	/**
	 * What replaces a mentioned name. Deliberately literal and untranslated: it
	 * replaces data inside a stored or exported record, not UI copy.
	 */
	const PLACEHOLDER = '@[teammate]';

	/**
	 * Hook the removal-time scrub.
	 *
	 * `delete_user` fires in wp_delete_user() before the account goes;
	 * `remove_user_from_blog` is the multisite equivalent for one site, and also
	 * fires for each site when a network admin deletes the user.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'delete_user', array( $this, 'scrub_user' ) );
		add_action( 'remove_user_from_blog', array( $this, 'scrub_user_on_blog' ), 10, 2 );
	}

	/**
	 * Replace "@<name>" with the placeholder in every note that lists the user as
	 * mentioned. The id stays in the list: the note editor relies on a stored
	 * mention outliving the roster, so a save never erases it.
	 *
	 * @param int $user_id User being removed.
	 * @return void
	 */
	public function scrub_user( $user_id ) {
		global $wpdb;

		$user_id = (int) $user_id;
		$user    = $user_id > 0 ? get_userdata( $user_id ) : false;
		if ( ! $user || ! function_exists( 'vakanssi_table' ) ) {
			return;
		}

		$repo  = new NoteRepository();
		$table = $repo->full_table();
		$id    = (string) $user_id;

		// The stored shape is a JSON list of ints with no spaces: [3], [3,15], [15,3].
		$rows = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_notes; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare(
				'SELECT id, body, mentions FROM %i WHERE mentions LIKE %s OR mentions LIKE %s OR mentions LIKE %s OR mentions LIKE %s',
				array(
					$table,
					'[' . $id . ']',
					'[' . $id . ',%',
					'%,' . $id . ',%',
					'%,' . $id . ']',
				)
			),
			ARRAY_A
		);

		$own = trim( (string) $user->display_name );
		if ( '' === $own ) {
			return;
		}

		if ( array() === $rows ) {
			return;
		}

		// The same roster the exporter matches against, so a hand-typed
		// "@Sam Taylor" is consumed whole when only "Sam" is removed.
		$roster = self::roster_names();

		foreach ( $rows as $row ) {
			// A few attempts: a concurrent editor save changes the body between the
			// read and the write, and must not be overwritten.
			$attempt = 0;
			while ( $attempt < 3 && is_array( $row ) ) {
				++$attempt;
				$names = array_merge( array( $own ), $roster );
				foreach ( array_map( 'intval', (array) json_decode( (string) $row['mentions'], true ) ) as $other_id ) {
					$other = $other_id !== $user_id && $other_id > 0 ? get_userdata( $other_id ) : false;
					if ( $other ) {
						$names[] = trim( (string) $other->display_name );
					}
				}

				// Every mentioned name takes part in the match so that "@Sam Taylor"
				// is consumed whole; only the removed user's own name is replaced.
				$body = self::redact( (string) $row['body'], $names, array( $own ) );
				if ( $body === (string) $row['body'] ) {
					break;
				}

				if ( 1 === $repo->claim_body_rewrite( (int) $row['id'], $body, (string) $row['body'], (string) $row['mentions'] ) ) {
					break;
				}

				$row = $repo->find( (int) $row['id'] );
				if ( is_array( $row ) && $attempt >= 3 ) {
					// Never silently leave a name behind: record which note and user.
					( new \Vakanssi\Audit\AuditLogger() )->log( 'note', (int) $row['id'], 'mention_scrub_failed', array( 'user_id' => $user_id ) );
				}
			}
		}
	}

	/**
	 * Multisite: the user leaves one site (or is deleted from the network, which
	 * removes them from each site in turn).
	 *
	 * @param int $user_id User id.
	 * @param int $blog_id Site the user is removed from.
	 * @return void
	 */
	public function scrub_user_on_blog( $user_id, $blog_id ) {
		$switch = is_multisite() && get_current_blog_id() !== (int) $blog_id;
		if ( $switch ) {
			switch_to_blog( (int) $blog_id );
		}

		// The plugin's tables may not exist on a site that never activated it:
		// a failed query there is expected, not worth a logged database error.
		global $wpdb;
		$previous = $wpdb->suppress_errors( true );
		$this->scrub_user( $user_id );
		$wpdb->suppress_errors( $previous );

		if ( $switch ) {
			restore_current_blog();
		}
	}

	/**
	 * Replace "@<name>" with the placeholder.
	 *
	 * All names take part in one pass, longest first, so "@Sam Taylor" is
	 * consumed whole before the shorter "Sam" would leave " Taylor" behind. With
	 * `$only`, a match is replaced only when it equals one of those names
	 * (case-insensitive); the others are matched but left as written.
	 *
	 * The match must not continue into another letter, digit or underscore (a
	 * lookahead, not `\b`, which never fires after a name ending in punctuation),
	 * and the "@" must not follow a character that makes it part of an email
	 * address, so "edge@example.com" survives a teammate called "example".
	 *
	 * @param string        $body  Note body.
	 * @param string[]      $names Display names that may appear.
	 * @param string[]|null $only  Names to replace; null replaces every name in `$names`.
	 * @return string
	 */
	public static function redact( $body, array $names, $only = null ) {
		$names = array_values( array_unique( array_filter( array_map( 'trim', array_map( 'strval', $names ) ), 'strlen' ) ) );
		if ( array() === $names ) {
			return $body;
		}

		usort(
			$names,
			static function ( $a, $b ) {
				return strlen( $b ) - strlen( $a );
			}
		);

		$replace = null === $only ? $names : array_map( 'trim', array_map( 'strval', $only ) );
		$replace = array_values( array_filter( $replace, 'strlen' ) );

		$alternation = implode( '|', array_map( 'preg_quote', $names, array_fill( 0, count( $names ), '/' ) ) );
		$pattern     = '/(?<![\p{L}\p{N}_.+-])@(' . $alternation . ')(?![\p{L}\p{N}_])/iu';
		$result      = preg_replace_callback(
			$pattern,
			static function ( $m ) use ( $replace ) {
				// Same engine and flags as the match itself, so no mbstring needed.
				foreach ( $replace as $name ) {
					if ( 1 === preg_match( '/^' . preg_quote( $name, '/' ) . '$/iu', $m[1] ) ) {
						return MentionRedaction::PLACEHOLDER;
					}
				}

				return $m[0];
			},
			$body
		);

		if ( null === $result ) {
			// Invalid UTF-8 in a display name this code does not control: one bad
			// name must not break the whole operation, so fall back to a
			// boundary-unaware replace of the names to be replaced.
			foreach ( $names as $name ) {
				if ( in_array( strtolower( $name ), array_map( 'strtolower', $replace ), true ) ) {
					$body = str_ireplace( '@' . $name, self::PLACEHOLDER, $body );
				}
			}
			return $body;
		}

		return $result;
	}

	/**
	 * Display names of the staff roster: the people an @mention can name.
	 * Shared by the exporter and the removal scrub so they cannot disagree.
	 *
	 * @return string[]
	 */
	public static function roster_names() {
		$names = array();
		foreach ( get_users(
			array(
				'role__in' => array( 'administrator', 'vakanssi_recruiter', 'vakanssi_hiring_manager', 'vakanssi_hr' ),
				'number'   => 200,
				'orderby'  => 'display_name',
			)
		) as $user ) {
			$names[] = trim( (string) $user->display_name );
		}

		return $names;
	}
}
