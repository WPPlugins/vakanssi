<?php
/**
 * Duplicate a job posting.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds a "Duplicate" row action to the jobs list so a recruiter can clone an
 * existing posting — the common "repost the same role" workflow — as a new
 * draft, carrying the description, all job-detail meta, and taxonomy terms. The
 * copy is a draft (nothing goes live until reviewed) and drops the unique job
 * identifier so the clone gets its own on publish.
 */
final class JobDuplicator {

	const ACTION = 'vakanssi_duplicate_job';

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_filter( 'post_row_actions', array( $this, 'row_action' ), 10, 2 );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Add the "Duplicate" link to a job row's actions.
	 *
	 * @param array<string, string> $actions Existing row actions.
	 * @param \WP_Post              $post    The row's post.
	 * @return array<string, string>
	 */
	public function row_action( $actions, $post ) {
		if ( ! $post instanceof \WP_Post || JobPostType::POST_TYPE !== $post->post_type ) {
			return $actions;
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return $actions;
		}

		$url = wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::ACTION,
					'job'    => (int) $post->ID,
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION . '_' . (int) $post->ID
		);

		$actions['vakanssi_duplicate'] = sprintf(
			'<a href="%s">%s</a>',
			esc_url( $url ),
			esc_html__( 'Duplicate', 'vakanssi' )
		);

		return $actions;
	}

	/**
	 * Handle the duplicate request (row-action link).
	 *
	 * @return void
	 */
	public function handle() {
		$source_id = isset( $_GET['job'] ) ? absint( wp_unslash( $_GET['job'] ) ) : 0;
		check_admin_referer( self::ACTION . '_' . $source_id );

		if ( ! current_user_can( 'edit_post', $source_id ) ) {
			wp_die( esc_html__( 'You do not have permission to duplicate this job.', 'vakanssi' ), '', array( 'response' => 403 ) );
		}

		$new_id = $this->duplicate( $source_id );
		if ( is_wp_error( $new_id ) ) {
			wp_die( esc_html( $new_id->get_error_message() ), '', array( 'response' => 500 ) );
		}

		wp_safe_redirect( admin_url( 'post.php?post=' . (int) $new_id . '&action=edit' ) );
		exit;
	}

	/**
	 * Clone a job into a new draft. Copies the post body, all `_vakanssi_job_*`
	 * meta (except the unique identifier), and every taxonomy term.
	 *
	 * @param int $source_id Job to clone.
	 * @return int|\WP_Error New draft id, or an error.
	 */
	public function duplicate( $source_id ) {
		$source_id = (int) $source_id;
		$source    = get_post( $source_id );
		if ( ! $source || JobPostType::POST_TYPE !== $source->post_type ) {
			return new \WP_Error( 'vakanssi_not_found', __( 'Job not found.', 'vakanssi' ), array( 'status' => 404 ) );
		}

		// wp_insert_post() and add_post_meta() unslash what they are given, so
		// the copied values are slashed or a backslash in them is lost.
		$new_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => JobPostType::POST_TYPE,
					'post_status'  => 'draft',
					/* translators: %s: original job title. */
					'post_title'   => sprintf( __( '%s (copy)', 'vakanssi' ), $source->post_title ),
					'post_content' => $source->post_content,
					'post_excerpt' => $source->post_excerpt,
				)
			),
			true
		);
		if ( is_wp_error( $new_id ) ) {
			return $new_id;
		}
		$new_id = (int) $new_id;

		// Copy job-detail meta. A prefix scan rather than a fixed list, so meta a
		// third party attaches to a job travels with the clone too; the keys
		// that must NOT travel are named by JobFields::non_transferable_meta().
		// That list used to be a single inline check for the identifier, which
		// silently stopped being complete the moment a second per-post key
		// existed. Read each key's values already-unserialized so array-valued
		// meta (e.g. employment types) round-trips correctly.
		$never = JobFields::non_transferable_meta();
		foreach ( array_keys( get_post_meta( $source_id ) ) as $key ) {
			if ( 0 !== strpos( (string) $key, '_vakanssi_job_' ) || in_array( (string) $key, $never, true ) ) {
				continue;
			}
			foreach ( get_post_meta( $source_id, $key, false ) as $value ) {
				add_post_meta( $new_id, $key, wp_slash( $value ) );
			}
		}

		// Copy taxonomy terms (departments, etc.).
		foreach ( get_object_taxonomies( JobPostType::POST_TYPE ) as $taxonomy ) {
			$terms = wp_get_object_terms( $source_id, $taxonomy, array( 'fields' => 'ids' ) );
			if ( ! is_wp_error( $terms ) && ! empty( $terms ) ) {
				wp_set_object_terms( $new_id, array_map( 'intval', $terms ), $taxonomy );
			}
		}

		return $new_id;
	}
}
