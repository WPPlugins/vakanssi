<?php
/**
 * Hiring-role roster: the single source of truth for who may be an interviewer.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Interviews;

use Vakanssi\Support\PlainText;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The interviewer picker ({@see InterviewAssets::interviewers()}) and the
 * write-time / send-time roster guard (below) both need the exact same set of
 * roles — keeping the role list in one place means the picker and the guard
 * can never drift apart.
 *
 * The guard is a security boundary: without it, any WordPress user id (e.g. a
 * Subscriber) could be persisted as an interviewer and later mailed the
 * candidate's PII (name + email, as a named ATTENDEE) in a calendar invite.
 * Client-supplied user ids are validated against a team roster.
 */
final class InterviewerRoster {

	/**
	 * Roles allowed to be interviewers.
	 */
	const ROLES = array( 'administrator', 'vakanssi_recruiter', 'vakanssi_hiring_manager', 'vakanssi_hr' );

	/**
	 * All roster users, as `{id,name}` options — for admin pickers (e.g. the
	 * Interviews drawer panel's "Interviewers" select).
	 *
	 * @param int $number Max users to return.
	 * @return array<int, array{id:int, name:string}>
	 */
	public static function all( $number = 100 ) {
		$users = get_users(
			array(
				'role__in' => self::ROLES,
				'number'   => $number,
				'orderby'  => 'display_name',
				'fields'   => array( 'ID', 'display_name' ),
			)
		);

		$out = array();
		foreach ( $users as $user ) {
			$out[] = array(
				'id'   => (int) $user->ID,
				// Plain text for the pickers' JSON: WordPress stores display
				// names entity-escaped (`Bea &amp; Co`).
				'name' => PlainText::from_html( $user->display_name ),
			);
		}

		return $out;
	}

	/**
	 * The subset of the given ids that ARE on the hiring roster.
	 *
	 * @param array $ids Candidate user ids (untrusted).
	 * @return array<int, int> Valid, de-duplicated ids.
	 */
	public static function valid_ids( array $ids ) {
		$ids = self::clean_ids( $ids );
		if ( empty( $ids ) ) {
			return array();
		}

		$found = get_users(
			array(
				'role__in' => self::ROLES,
				'include'  => $ids,
				'fields'   => 'ID',
			)
		);

		return array_values( array_unique( array_map( 'intval', $found ) ) );
	}

	/**
	 * The subset of the given ids that are NOT on the hiring roster — used to
	 * name the rejected ids in a validation error without exposing any other
	 * account data about them.
	 *
	 * @param array $ids Candidate user ids (untrusted).
	 * @return array<int, int>
	 */
	public static function invalid_ids( array $ids ) {
		$ids = self::clean_ids( $ids );
		if ( empty( $ids ) ) {
			return array();
		}

		return array_values( array_diff( $ids, self::valid_ids( $ids ) ) );
	}

	/**
	 * Cast to positive, de-duplicated ints.
	 *
	 * @param array $ids Raw ids.
	 * @return array<int, int>
	 */
	private static function clean_ids( array $ids ) {
		$ids = array_unique( array_map( 'intval', $ids ) );
		$ids = array_filter(
			$ids,
			static function ( $id ) {
				return $id > 0;
			}
		);

		return array_values( $ids );
	}
}
