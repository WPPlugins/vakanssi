<?php
/**
 * Location term <-> locality meta sync.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs;

use Vakanssi\Security\Capabilities;
use Vakanssi\Support\PlainText;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps the {@see JobTaxonomies::LOCATION} taxonomy and the free-text
 * `_vakanssi_job_locality` meta in sync so a job saved through the Job
 * details meta box is both correctly described (schema/eligibility, which
 * read the meta) and correctly filterable ([vakanssi_jobs location=…], which
 * queries the taxonomy). Before this class the two systems were populated by
 * separate UI (a text field vs. a block-editor sidebar panel) and routinely
 * drifted apart — jobs with locality text but no term silently vanished from
 * location-filtered listings.
 *
 * Term reuse is slug-based via {@see term_exists()} (WordPress's own
 * `sanitize_title()` comparison), so "tel aviv" and "Tel Aviv" resolve to the
 * same term. This is intentionally case/whitespace-insensitive; distinct
 * names that happen to slugify identically (e.g. accented variants) will also
 * merge — an accepted tradeoff for a single, coarse "pick or add" control.
 */
class LocationTermSync {

	/**
	 * Term meta key: ISO country code copied from the job that created the term.
	 */
	const TERM_META_COUNTRY = 'vakanssi_country';

	/**
	 * Option flagging that the one-time backfill has already run.
	 */
	const BACKFILL_OPTION = 'vakanssi_location_terms_backfilled';

	/**
	 * Sentinel posted value meaning "the add-new-location text field is in use".
	 */
	const NEW_TERM_VALUE = '__new';

	/**
	 * Location names as they were before an edit, by term id, between the
	 * `edit_terms` and `edited_{taxonomy}` hooks of one wp_update_term().
	 *
	 * @var array<int, string>
	 */
	private $names_before_edit = array();

	/**
	 * A job's city before a write outside the Job details box, by job id,
	 * between the pre and post meta hooks of that write.
	 *
	 * @var array<int, string>
	 */
	private $city_before_write = array();

	/**
	 * Depth of writes that keep the location term in step themselves (the
	 * Job details box save, a rename, a delete), so the meta hooks leave them
	 * alone.
	 *
	 * @var int
	 */
	private static $syncing = 0;

	/**
	 * Posts wp_delete_post() is deleting right now. It removes a post's terms
	 * before its meta, so following the meta deletes would put a deleted
	 * remote job back on "Remote".
	 *
	 * @var array<int, bool>
	 */
	private $deleting = array();

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'init', array( $this, 'register_term_meta' ) );
		add_action( 'admin_init', array( $this, 'maybe_backfill' ) );
		add_action( 'edit_terms', array( $this, 'remember_name_before_edit' ), 10, 2 );
		add_action( 'edited_' . JobTaxonomies::LOCATION, array( $this, 'resync_renamed_term' ) );
		add_action( 'delete_' . JobTaxonomies::LOCATION, array( $this, 'clear_city_of_deleted_term' ), 10, 4 );
		add_action( 'update_post_meta', array( $this, 'remember_city_before_write' ), 10, 3 );
		add_action( 'delete_post_meta', array( $this, 'remember_city_before_write' ), 10, 3 );
		add_action( 'updated_post_meta', array( $this, 'follow_written_city' ), 10, 4 );
		add_action( 'added_post_meta', array( $this, 'follow_written_city' ), 10, 4 );
		add_action( 'deleted_post_meta', array( $this, 'follow_deleted_city' ), 10, 3 );
		add_action( 'before_delete_post', array( $this, 'mark_deleting' ) );
		add_action( 'after_delete_post', array( $this, 'unmark_deleting' ) );
	}

	/**
	 * Note that a post is being deleted.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	public function mark_deleting( $post_id ) {
		$this->deleting[ (int) $post_id ] = true;
	}

	/**
	 * Note that a post's deletion finished.
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	public function unmark_deleting( $post_id ) {
		unset( $this->deleting[ (int) $post_id ] );
	}

	/**
	 * Run a write of the city that keeps the location term in step itself,
	 * without the meta hooks below acting on it too.
	 *
	 * @param callable $write The write.
	 * @return mixed What the write returned.
	 */
	public static function quietly( callable $write ) {
		++self::$syncing;
		try {
			return $write();
		} finally {
			--self::$syncing;
		}
	}

	/**
	 * Before the city meta is updated or deleted, note what it was.
	 *
	 * @param mixed  $meta_id   Meta id(s).
	 * @param int    $object_id Post id.
	 * @param string $meta_key  Meta key.
	 * @return void
	 */
	public function remember_city_before_write( $meta_id, $object_id, $meta_key ) {
		if ( JobFields::META_LOCALITY !== $meta_key || self::$syncing > 0 || (int) $object_id <= 0 ) {
			return;
		}
		$this->city_before_write[ (int) $object_id ] = (string) get_post_meta( (int) $object_id, JobFields::META_LOCALITY, true );
	}

	/**
	 * The city meta was added or updated outside the Job details box (the
	 * REST API, another plugin, a script): move the location term with it.
	 *
	 * @param int    $meta_id   Meta id.
	 * @param int    $object_id Post id.
	 * @param string $meta_key  Meta key.
	 * @param mixed  $value     New value.
	 * @return void
	 */
	public function follow_written_city( $meta_id, $object_id, $meta_key, $value ) {
		$object_id = (int) $object_id;
		// Object id 0 is a delete across every post (delete_post_meta_by_key()),
		// and get_post( 0 ) would read the global post instead.
		if ( JobFields::META_LOCALITY !== $meta_key || self::$syncing > 0 || $object_id <= 0 || isset( $this->deleting[ $object_id ] ) ) {
			unset( $this->city_before_write[ $object_id ] );
			return;
		}
		$before = isset( $this->city_before_write[ $object_id ] ) ? $this->city_before_write[ $object_id ] : '';
		unset( $this->city_before_write[ $object_id ] );

		self::quietly(
			function () use ( $object_id, $before, $value ) {
				$this->follow_city( $object_id, $before, is_scalar( $value ) ? (string) $value : '' );
			}
		);
	}

	/**
	 * The city meta was deleted outside the Job details box.
	 *
	 * @param mixed  $meta_ids  Meta ids.
	 * @param int    $object_id Post id.
	 * @param string $meta_key  Meta key.
	 * @return void
	 */
	public function follow_deleted_city( $meta_ids, $object_id, $meta_key ) {
		$this->follow_written_city( 0, $object_id, $meta_key, '' );
	}

	/**
	 * Move a job's location term from its old city to its new one, the way a
	 * Job details save would: the term that named the old city goes, the
	 * term for the new city is found or created and added, and the job's
	 * other location terms stay. Up to 1.2.4 only the box save did this, so
	 * a city changed over REST left the job filed under the old place.
	 *
	 * Sample jobs are left alone: the setup wizard writes their city, and a
	 * term made for them would outlive "Remove sample content".
	 *
	 * @param int    $post_id Job id.
	 * @param string $before  City before the write.
	 * @param string $after   City after the write.
	 * @return void
	 */
	private function follow_city( $post_id, $before, $after ) {
		$post = get_post( $post_id );
		if ( ! $post || JobPostType::POST_TYPE !== $post->post_type || SampleJobs::STATUS === $post->post_status ) {
			return;
		}

		$old_key = TermNames::key( $before );
		$new_key = TermNames::key( $after );
		if ( $old_key === $new_key ) {
			return;
		}

		$terms = wp_get_object_terms( $post_id, JobTaxonomies::LOCATION );
		if ( is_wp_error( $terms ) ) {
			return;
		}

		$ids   = array();
		$found = false;
		foreach ( $terms as $term ) {
			$key = TermNames::key( $term->name );
			if ( '' !== $old_key && $key === $old_key ) {
				continue;
			}
			$found = $found || ( '' !== $new_key && $key === $new_key );
			$ids[] = (int) $term->term_id;
		}

		if ( '' !== $new_key && ! $found ) {
			$term_id = $this->find_or_create_term( PlainText::from_html( $after ), (string) get_post_meta( $post_id, JobFields::META_COUNTRY, true ) );
			if ( $term_id > 0 ) {
				$ids[] = $term_id;
			}
		}

		if ( array() === $ids && 'remote' === (string) get_post_meta( $post_id, JobFields::META_WORKPLACE, true ) ) {
			$ids[] = $this->find_or_create_term( 'Remote', '' );
		}

		wp_set_object_terms( $post_id, array_values( array_filter( $ids ) ), JobTaxonomies::LOCATION, false );
	}

	/**
	 * Register the term meta that carries a location's ISO country code.
	 *
	 * @return void
	 */
	public function register_term_meta() {
		register_term_meta(
			JobTaxonomies::LOCATION,
			self::TERM_META_COUNTRY,
			array(
				'type'              => 'string',
				'single'            => true,
				'sanitize_callback' => array( new JobFields(), 'sanitize_country' ),
				'show_in_rest'      => false,
				'auth_callback'     => function () {
					return current_user_can( Capabilities::MANAGE_JOBS );
				},
			)
		);
	}

	/**
	 * Apply the location save contract for one job and return the canonical
	 * locality string to store in {@see JobFields::META_LOCALITY}.
	 *
	 * Contract (the Job details box since 1.2.5, which posts `$shown`):
	 *  - Numeric `$term_id_or_text` -> that existing term. Posted locality
	 *    text is ignored. If `$country` is empty and the term carries a
	 *    country, both the `$country` by-ref argument and
	 *    JobFields::META_COUNTRY are updated from the term's country meta. A
	 *    remote job picking the "Remote" term gets no city.
	 *  - `"__new"` -> the typed name finds or creates a term (copying
	 *    $country onto a new one). A name that cannot be a term
	 *    (TermNames::usable()) counts as no name.
	 *  - Either way, when the picker was left on what it opened on and the
	 *    job already has that term, the job's other location terms are kept
	 *    (a no-op save of an imported multi-location job changes nothing);
	 *    otherwise the term replaces them (see file_under()).
	 *  - `""`, a stale id, or `"__new"` with no usable name -> no location:
	 *    the job's location terms and city are cleared (the country stays).
	 *    A remote job instead gets the "Remote" term and an empty city.
	 *
	 * `$shown` null means a form rendered before 1.2.5 (no marker posted),
	 * which also read the typed name for `""` and a stale id; that reading is
	 * kept for it. The current box only fills the name field for `"__new"`:
	 * it used to hold the saved city always, so clearing the picker kept the
	 * city and a deleted location came back on the next save.
	 *
	 * @param int         $post_id         Job post id.
	 * @param string      $term_id_or_text Posted `vakanssi_location_term` value: numeric id, "__new", or "".
	 * @param string      $locality_text   Posted (unsanitised is fine; sanitised here) `vakanssi_locality` text.
	 * @param string      $workplace       Sanitised workplace value (onsite|hybrid|remote).
	 * @param string      $country         Sanitised country just written to JobFields::META_COUNTRY (by reference: may be filled from term meta).
	 * @param string|null $shown           Picker value the box opened on (`vakanssi_location_term_shown`), or null for an older form.
	 * @return string Canonical locality string to store.
	 */
	public function sync( $post_id, $term_id_or_text, $locality_text, $workplace, &$country, $shown = null ) {
		$post_id         = (int) $post_id;
		$term_id_or_text = (string) $term_id_or_text;
		$locality_text   = trim( (string) $locality_text );
		$untouched       = null !== $shown && (string) $shown === $term_id_or_text;
		$current         = wp_get_object_terms( $post_id, JobTaxonomies::LOCATION, array( 'fields' => 'ids' ) );
		$current         = is_wp_error( $current ) ? array() : array_map( 'intval', $current );

		// Branch 1: an existing term was explicitly picked. The picker wins
		// over any stray posted locality text.
		if ( is_numeric( $term_id_or_text ) && (int) $term_id_or_text > 0 ) {
			$term = get_term( (int) $term_id_or_text, JobTaxonomies::LOCATION );
			if ( $term && ! is_wp_error( $term ) ) {
				$this->file_under( $post_id, (int) $term->term_id, $untouched, $current );

				if ( '' === $country ) {
					$term_country = (string) get_term_meta( $term->term_id, self::TERM_META_COUNTRY, true );
					if ( '' !== $term_country ) {
						$country = $term_country;
						update_post_meta( $post_id, JobFields::META_COUNTRY, $term_country );
					}
				}

				// "Remote" is a filter bucket, not a city: as a city it read
				// "Remote Remote" in listings.
				if ( 'remote' === $workplace && 'remote' === $term->slug ) {
					return '';
				}

				return self::plain_name( $term );
			}
			// The posted id no longer resolves to a real term (deleted between
			// render and save): no location below, or the old text reading for
			// an older form.
		}

		// Branch 2: the typed name. A name that cannot be a term (nothing
		// visible, or nothing left once slugged) is treated as no location at
		// all rather than stored as invisible text.
		$reads_text = null === $shown || self::NEW_TERM_VALUE === $term_id_or_text;
		$term_id    = $reads_text && '' !== $locality_text ? $this->find_or_create_term( $locality_text, $country ) : 0;
		if ( $term_id > 0 ) {
			$term = get_term( $term_id, JobTaxonomies::LOCATION );
			$this->file_under( $post_id, $term_id, $untouched, $current );

			return $term && ! is_wp_error( $term ) ? self::plain_name( $term ) : $locality_text;
		}

		// No location: remote jobs still need to be filterable, so they get the
		// "Remote" term and an intentionally empty locality meta.
		if ( 'remote' === $workplace ) {
			$term_id = $this->find_or_create_term( 'Remote', '' );
			$this->file_under( $post_id, $term_id, $untouched, $current );

			return '';
		}

		// Onsite/hybrid with no location: clear the assignment.
		wp_set_object_terms( $post_id, array(), JobTaxonomies::LOCATION, false );

		return '';
	}

	/**
	 * Put a job on one location term: alongside its others when the picker
	 * was left on what it opened on and the job already had the term, else
	 * alone.
	 *
	 * @param int   $post_id   Job id.
	 * @param int   $term_id   Term id (0 clears).
	 * @param bool  $untouched Whether the picker posted what it opened on.
	 * @param int[] $current   The job's location term ids before this save.
	 * @return void
	 */
	private function file_under( $post_id, $term_id, $untouched, array $current ) {
		if ( $untouched && $term_id > 0 && in_array( $term_id, $current, true ) ) {
			return;
		}
		wp_set_object_terms( $post_id, $term_id > 0 ? array( $term_id ) : array(), JobTaxonomies::LOCATION, false );
	}

	/**
	 * A term's name as the plain text the city field holds.
	 *
	 * WordPress stores term names HTML-encoded ("Haifa &amp; Krayot"); copied
	 * into the city as is, every plain-text output (JobPosting JSON, the
	 * board's job filter, the REST API) showed the entity instead of "&".
	 *
	 * @param \WP_Term $term Term.
	 * @return string
	 */
	public static function plain_name( $term ) {
		return TermNames::plain_text( $term->name );
	}

	/**
	 * Find a location term by (slug-insensitive) name, or create it.
	 *
	 * @param string $name    Term name, unslashed.
	 * @param string $country ISO country code to store as term meta when the term is newly created.
	 * @return int Term id, or 0 when the name cannot be a term (see TermNames::usable()).
	 */
	private function find_or_create_term( $name, $country ) {
		$created = false;
		$term_id = TermNames::find_or_create( $name, JobTaxonomies::LOCATION, $created );
		if ( $created && '' !== $country ) {
			update_term_meta( $term_id, self::TERM_META_COUNTRY, $country );
		}

		return $term_id;
	}

	/**
	 * One-time backfill: assign a location term to every job that currently
	 * has none, using its existing locality/workplace meta. Gated on the
	 * MANAGE_JOBS capability (so it only runs for a job-capable admin visit)
	 * and on an option so it only ever runs once.
	 *
	 * @return void
	 */
	public function maybe_backfill() {
		if ( '1' === get_option( self::BACKFILL_OPTION ) ) {
			return;
		}
		if ( ! current_user_can( Capabilities::MANAGE_JOBS ) ) {
			return;
		}

		$job_ids = get_posts(
			array(
				'post_type'      => JobPostType::POST_TYPE,
				// 'any' skips statuses excluded from search; the sample status is
				// one (SampleJobs) and its jobs carry locations too.
				'post_status'    => array( 'any', SampleJobs::STATUS ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		);

		foreach ( $job_ids as $job_id ) {
			$existing = wp_get_object_terms( $job_id, JobTaxonomies::LOCATION, array( 'fields' => 'ids' ) );
			if ( ! empty( $existing ) ) {
				continue;
			}

			$locality  = (string) get_post_meta( $job_id, JobFields::META_LOCALITY, true );
			$workplace = (string) get_post_meta( $job_id, JobFields::META_WORKPLACE, true );
			$country   = (string) get_post_meta( $job_id, JobFields::META_COUNTRY, true );

			$term_id = '' !== $locality ? $this->find_or_create_term( $locality, $country ) : 0;
			if ( $term_id > 0 ) {
				wp_set_object_terms( $job_id, array( $term_id ), JobTaxonomies::LOCATION, false );
			} elseif ( 'remote' === $workplace ) {
				$term_id = $this->find_or_create_term( 'Remote', '' );
				wp_set_object_terms( $job_id, array( $term_id ), JobTaxonomies::LOCATION, false );
			}
		}

		update_option( self::BACKFILL_OPTION, '1' );
	}

	/**
	 * Remember a location's name before wp_update_term() changes it, so the
	 * edited hook can tell a rename from any other edit.
	 *
	 * @param int    $term_id  Term id.
	 * @param string $taxonomy Taxonomy.
	 * @return void
	 */
	public function remember_name_before_edit( $term_id, $taxonomy ) {
		if ( JobTaxonomies::LOCATION !== $taxonomy ) {
			return;
		}
		$term = get_term( (int) $term_id, JobTaxonomies::LOCATION );
		if ( $term instanceof \WP_Term ) {
			$this->names_before_edit[ (int) $term_id ] = self::plain_name( $term );
		}
	}

	/**
	 * When a Location term is renamed, move the city text of the jobs that
	 * named it to the new name. `display_label` is user-authored free text and
	 * is never touched here.
	 *
	 * Only a real rename acts: every term edit fires this hook, and up to
	 * 1.2.4 a description-only edit rewrote cities too. Only jobs tagged with
	 * this term itself count (a parent's query also returns its children's
	 * jobs, which gave Tel Aviv jobs the city "Israel"), and only those whose
	 * city is this term's old name: a job also tagged with another location
	 * keeps the city it names, and a remote job (no city) never gets "Remote".
	 *
	 * @param int $term_id Edited term id.
	 * @return void
	 */
	public function resync_renamed_term( $term_id ) {
		$term_id = (int) $term_id;
		$before  = isset( $this->names_before_edit[ $term_id ] ) ? $this->names_before_edit[ $term_id ] : null;
		unset( $this->names_before_edit[ $term_id ] );

		$term = get_term( $term_id, JobTaxonomies::LOCATION );
		if ( null === $before || ! $term instanceof \WP_Term ) {
			return;
		}
		$after = self::plain_name( $term );
		if ( $after === $before ) {
			return;
		}

		$job_ids = get_posts(
			array(
				'post_type'      => JobPostType::POST_TYPE,
				// 'any' skips statuses excluded from search; the sample status is
				// one (SampleJobs) and its jobs carry locations too.
				// Trash too: a trashed job restored later would show the old name.
				'post_status'    => array( 'any', SampleJobs::STATUS, 'trash' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- unbounded on purpose, ids only: every job tagged with the location term an admin just renamed (edited_ hook), so each one's stored locality text can be resynced.
					array(
						'taxonomy'         => JobTaxonomies::LOCATION,
						'field'            => 'term_id',
						'terms'            => array( $term->term_id ),
						'include_children' => false,
					),
				),
			)
		);

		$old_key = TermNames::key( $before );
		foreach ( $job_ids as $job_id ) {
			if ( '' !== $old_key && TermNames::key( get_post_meta( $job_id, JobFields::META_LOCALITY, true ) ) === $old_key ) {
				self::quietly(
					static function () use ( $job_id, $after ) {
						update_post_meta( $job_id, JobFields::META_LOCALITY, wp_slash( $after ) );
					}
				);
			}
		}
	}

	/**
	 * When a Location term is deleted, clear the city of each job whose city
	 * was that location, so the job page and its Google data stop naming a
	 * place the job is no longer filed under (its country stays). The job
	 * editor's readiness checklist then asks for a city.
	 *
	 * A job also tagged with another location keeps a city that names that
	 * other location, and a remote job left with no location gets Remote.
	 *
	 * @param int   $term_id      Deleted term id.
	 * @param int   $tt_id        Term taxonomy id.
	 * @param mixed $deleted_term The term as it was (WP_Term).
	 * @param int[] $object_ids   Objects that had the term.
	 * @return void
	 */
	public function clear_city_of_deleted_term( $term_id, $tt_id, $deleted_term, $object_ids ) {
		if ( ! $deleted_term instanceof \WP_Term ) {
			return;
		}
		$key = TermNames::key( $deleted_term->name );

		foreach ( (array) $object_ids as $object_id ) {
			$object_id = (int) $object_id;
			if ( JobPostType::POST_TYPE !== get_post_type( $object_id ) ) {
				continue;
			}
			if ( '' !== $key && TermNames::key( get_post_meta( $object_id, JobFields::META_LOCALITY, true ) ) === $key ) {
				self::quietly(
					static function () use ( $object_id ) {
						update_post_meta( $object_id, JobFields::META_LOCALITY, '' );
					}
				);
			}
			// A remote job left with no location stays filterable as Remote, as
			// a save would leave it. Not when Remote itself is what was deleted:
			// that would bring it straight back.
			if ( 'remote' !== $deleted_term->slug
				&& 'remote' === (string) get_post_meta( $object_id, JobFields::META_WORKPLACE, true )
				&& array() === wp_get_object_terms( $object_id, JobTaxonomies::LOCATION, array( 'fields' => 'ids' ) ) ) {
				$remote = $this->find_or_create_term( 'Remote', '' );
				if ( $remote > 0 ) {
					wp_set_object_terms( $object_id, array( $remote ), JobTaxonomies::LOCATION, false );
				}
			}
		}
	}
}
