<?php
/**
 * Activity / audit-log repository.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Database\Repositories;

use Vakanssi\Database\Repository;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Persists rows to the `vakanssi_activity` (audit log) table.
 */
class ActivityRepository extends Repository {

	/**
	 * {@inheritDoc}
	 */
	protected function table() {
		return 'activity';
	}

	/**
	 * {@inheritDoc}
	 */
	protected function formats() {
		return array(
			'entity_type' => '%s',
			'entity_id'   => '%d',
			'user_id'     => '%d',
			'action'      => '%s',
			'changes'     => '%s',
			'ip_address'  => '%s',
			'created_at'  => '%s',
		);
	}

	/**
	 * Fetch the most recent activity rows for one entity (newest first).
	 *
	 * @param string $entity_type Entity type, e.g. `application`.
	 * @param int    $entity_id   Entity id.
	 * @param int    $limit       Maximum rows.
	 * @return array<int, array<string, mixed>>
	 */
	public function for_entity( $entity_type, $entity_id, $limit = 50 ) {
		global $wpdb;

		$table = $this->full_table();

		return $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_activity; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare(
				'SELECT * FROM %i WHERE entity_type = %s AND entity_id = %d ORDER BY id DESC LIMIT %d',
				array( $table, $entity_type, (int) $entity_id, (int) $limit )
			),
			ARRAY_A
		);
	}

	/**
	 * The newest activity rows across one entity and a set of child entities,
	 * in one query: a candidate's own rows plus those of its applications.
	 *
	 * Order is newest `created_at` first. Rows in the same second keep a fixed
	 * order: the primary entity's rows first, then the children by ascending id,
	 * each newest id first. That is the order the candidate profile produced
	 * when it merged one {@see for_entity()} read per application and sorted
	 * the lot by `created_at` with usort(), which is stable from PHP 8.0 (on
	 * 7.4 rows in the same second came out in no defined order).
	 * The one difference: that merge capped each entity at its 50 highest ids
	 * before sorting, which only changes the result when an entity has a row
	 * with a NEWER `created_at` than 50 rows with higher ids. The plugin's own
	 * writes are stamped at insert time ({@see \Vakanssi\Database\Repository::insert()}),
	 * so ids and times rise together and the two agree; only a backdated row
	 * (the demo seeder, or a `vakanssi/audit/row` filter setting `created_at`)
	 * can split them, and then this returns the 50 newest by time.
	 *
	 * Only the ids passed are read: the caller narrows `$child_ids` to what the
	 * viewer may see before calling.
	 *
	 * @param string          $type       Primary entity type, e.g. `candidate`.
	 * @param int             $id         Primary entity id.
	 * @param string          $child_type Child entity type, e.g. `application`.
	 * @param array<int, int> $child_ids  Child entity ids.
	 * @param int             $limit      Maximum rows.
	 * @return array<int, array<string, mixed>>
	 */
	public function newest_for_entity_and_children( $type, $id, $child_type, array $child_ids, $limit = 50 ) {
		global $wpdb;

		$table     = $this->full_table();
		$child_ids = array_values( array_unique( array_filter( array_map( 'intval', $child_ids ) ) ) );

		if ( ! $child_ids ) {
			return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_activity; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
				$wpdb->prepare(
					'SELECT * FROM %i WHERE entity_type = %s AND entity_id = %d ORDER BY created_at DESC, id DESC LIMIT %d',
					array( $table, $type, (int) $id, (int) $limit )
				),
				ARRAY_A
			);
		}

		// The table identifier and the primary pair come first, then the child
		// type and the id list, then the tie-break type and the LIMIT.
		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_activity; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare(
				'SELECT * FROM %i WHERE ( entity_type = %s AND entity_id = %d ) OR ( entity_type = %s AND entity_id IN (' . implode( ', ', array_fill( 0, count( $child_ids ), '%d' ) ) . ') ) ORDER BY created_at DESC, entity_type = %s DESC, entity_id ASC, id DESC LIMIT %d',
				array_merge( array( $table, $type, (int) $id, $child_type ), $child_ids, array( $type, (int) $limit ) )
			),
			ARRAY_A
		);
	}

	/**
	 * Fetch the single most recent activity row for one entity, or null.
	 *
	 * Best-effort "who/when last touched this" lookup (e.g. the REST 409
	 * edit-conflict response's `changed_by`/`changed_at` attribution) — a
	 * narrower, single-row sibling of {@see for_entity()}.
	 *
	 * @param string $entity_type Entity type, e.g. `application`.
	 * @param int    $entity_id   Entity id.
	 * @return array<string, mixed>|null
	 */
	public function latest_for_entity( $entity_type, $entity_id ) {
		global $wpdb;

		$table = $this->full_table();

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_activity; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
			$wpdb->prepare(
				'SELECT * FROM %i WHERE entity_type = %s AND entity_id = %d ORDER BY id DESC LIMIT 1',
				array( $table, $entity_type, (int) $entity_id )
			),
			ARRAY_A
		);

		return $row ? $row : null;
	}

	/**
	 * The single most recent activity row across several sources, or null.
	 *
	 * Each source names an entity type, the entity ids to search, and the
	 * actions that count (an empty list counts every action). A conflict
	 * response uses this to name the person who made the change that
	 * conflicted, not whoever acted last: a rating logged after a move must
	 * not make the move read as theirs.
	 *
	 * @param array<int, array{type: string, ids: int[], actions?: string[]}> $sources Sources to search.
	 * @return array<string, mixed>|null
	 */
	public function latest_for_sources( array $sources ) {
		global $wpdb;

		$table  = $this->full_table();
		$latest = null;
		foreach ( $sources as $source ) {
			$ids = array_values( array_filter( array_map( 'intval', isset( $source['ids'] ) ? (array) $source['ids'] : array() ) ) );
			if ( ! $ids || empty( $source['type'] ) ) {
				continue;
			}
			$actions = isset( $source['actions'] ) ? array_values( array_map( 'strval', (array) $source['actions'] ) ) : array();

			// One query per source (there are at most a few), each a fixed
			// statement; the newest row across them wins by id below.
			if ( $actions ) {
				$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_activity; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
					$wpdb->prepare(
						'SELECT * FROM %i WHERE entity_type = %s AND entity_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') AND action IN (' . implode( ', ', array_fill( 0, count( $actions ), '%s' ) ) . ') ORDER BY id DESC LIMIT 1',
						array_merge( array( $table, (string) $source['type'] ), $ids, $actions )
					),
					ARRAY_A
				);
			} else {
				$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- custom table vakanssi_activity; no WordPress API reads or writes plugin tables, and this result is not cached because it must be fresh for this request.
					$wpdb->prepare(
						'SELECT * FROM %i WHERE entity_type = %s AND entity_id IN (' . implode( ', ', array_fill( 0, count( $ids ), '%d' ) ) . ') ORDER BY id DESC LIMIT 1',
						array_merge( array( $table, (string) $source['type'] ), $ids )
					),
					ARRAY_A
				);
			}

			if ( $row && ( null === $latest || (int) $row['id'] > (int) $latest['id'] ) ) {
				$latest = $row;
			}
		}

		return $latest;
	}
}
