<?php
/**
 * Job abilities for AI assistants (WordPress Abilities API).
 *
 * @package Vakanssi
 */

namespace Vakanssi\Abilities;

use Vakanssi\Modules\Jobs\JobFields;
use Vakanssi\Modules\Jobs\JobPostType;
use Vakanssi\Modules\Jobs\JobTaxonomies;
use Vakanssi\Modules\Jobs\TermNames;
use Vakanssi\Support\Svg;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Three job abilities: list jobs, read one job, and create a draft job.
 *
 * Each one lets in exactly the people the core REST endpoint for jobs
 * (`wp/v2/vakanssi-jobs`) lets in for the same request in its edit context,
 * because both ask the job post type's own capabilities, which map to
 * `vakanssi_manage_jobs` ({@see JobPostType::register_post_type()}). The job
 * fields returned and accepted are the ones that endpoint exposes: a field
 * registered with `show_in_rest` off (the notification address) is never
 * read or written here.
 *
 * Creating a job always makes a draft. Publishing stays a person's decision.
 */
final class JobAbilities {

	/**
	 * Statuses the list can filter by, and lists when no status is given.
	 */
	const LIST_STATUSES = array( 'publish', 'draft', 'pending', 'private', 'future' );

	/**
	 * Most jobs one list call returns.
	 */
	const MAX_PER_PAGE = 50;

	/**
	 * Register the abilities. Runs on `wp_abilities_api_init`.
	 *
	 * @return void
	 */
	public function register() {
		// The plugin supports WordPress before 6.9, which has no Abilities API.
		// The bootstrap only hooks this on a WordPress that has it; the check
		// here keeps the calls below unreachable anywhere else.
		$has_api = function_exists( 'wp_register_ability' );
		if ( ! $has_api ) {
			return;
		}

		$meta = static function ( $readonly, $idempotent ) {
			return array(
				'annotations'  => array(
					'readonly'    => $readonly,
					'destructive' => false,
					'idempotent'  => $idempotent,
				),
				'public'       => true,
				'show_in_rest' => true,
				// Read by the MCP Adapter plugin: only abilities marked public
				// are offered to an AI assistant connected through it.
				'mcp'          => array( 'public' => true ),
			);
		};

		wp_register_ability(
			'vakanssi/list-jobs',
			array(
				'label'               => __( 'List jobs', 'vakanssi' ),
				'description'         => __( 'Lists the job posts on this site, newest first, with their status, link, departments and location. Filter by status or a search phrase. Contains no candidate data.', 'vakanssi' ),
				'category'            => AbilitiesBootstrap::CATEGORY,
				'input_schema'        => $this->list_input_schema(),
				'output_schema'       => $this->list_output_schema(),
				'execute_callback'    => array( $this, 'list_jobs' ),
				'permission_callback' => array( $this, 'can_manage_jobs' ),
				'meta'                => $meta( true, true ),
			)
		);

		wp_register_ability(
			'vakanssi/get-job',
			array(
				'label'               => __( 'Get a job', 'vakanssi' ),
				'description'         => __( 'Reads one job post by ID: title, status, description, departments and its job details (location, salary, employment type, closing date, apply link). Contains no candidate data.', 'vakanssi' ),
				'category'            => AbilitiesBootstrap::CATEGORY,
				'input_schema'        => $this->get_input_schema(),
				'output_schema'       => $this->get_output_schema(),
				'execute_callback'    => array( $this, 'get_job' ),
				'permission_callback' => array( $this, 'can_get_job' ),
				'meta'                => $meta( true, true ),
			)
		);

		wp_register_ability(
			'vakanssi/create-job-draft',
			array(
				'label'               => __( 'Create a job draft', 'vakanssi' ),
				'description'         => __( 'Creates a new job post as a draft, never published, so a person reviews and publishes it in WordPress. Returns the new job ID and its edit link.', 'vakanssi' ),
				'category'            => AbilitiesBootstrap::CATEGORY,
				'input_schema'        => $this->create_input_schema(),
				'output_schema'       => $this->create_output_schema(),
				'execute_callback'    => array( $this, 'create_job_draft' ),
				'permission_callback' => array( $this, 'can_create_jobs' ),
				'meta'                => $meta( false, false ),
			)
		);
	}

	// Permissions: the same capability checks as wp/v2/vakanssi-jobs.

	/**
	 * List: what the REST collection asks of an edit-context read.
	 *
	 * @return bool
	 */
	public function can_manage_jobs() {
		$type = get_post_type_object( JobPostType::POST_TYPE );
		return $type instanceof \WP_Post_Type && current_user_can( $type->cap->edit_posts );
	}

	/**
	 * Get: what the REST item route asks of an edit-context read, per job.
	 *
	 * An ID that is not a job gets a "not found" from the run for someone who
	 * manages jobs, and a plain refusal for anyone else, so the answer tells
	 * an outsider nothing about what the ID is.
	 *
	 * @param mixed $input Ability input.
	 * @return bool
	 */
	public function can_get_job( $input = null ) {
		$post = self::job_from_input( $input );
		if ( $post instanceof \WP_Post ) {
			return current_user_can( 'edit_post', $post->ID );
		}

		return $this->can_manage_jobs();
	}

	/**
	 * Create: what the REST collection asks of a create.
	 *
	 * @return bool
	 */
	public function can_create_jobs() {
		$type = get_post_type_object( JobPostType::POST_TYPE );
		return $type instanceof \WP_Post_Type
			&& current_user_can( $type->cap->edit_posts )
			&& current_user_can( $type->cap->create_posts );
	}

	// Execute callbacks.

	/**
	 * List jobs.
	 *
	 * @param mixed $input Validated input.
	 * @return array<string, mixed>
	 */
	public function list_jobs( $input = null ) {
		$input    = is_array( $input ) ? $input : array();
		$per_page = isset( $input['per_page'] ) ? max( 1, min( self::MAX_PER_PAGE, (int) $input['per_page'] ) ) : 20;
		$page     = isset( $input['page'] ) ? max( 1, (int) $input['page'] ) : 1;
		$statuses = self::LIST_STATUSES;
		if ( isset( $input['status'] ) && in_array( $input['status'], self::LIST_STATUSES, true ) ) {
			$statuses = array( $input['status'] );
		}

		// Ask the database only for jobs the reader may edit, so `total` counts
		// what they can see. This follows map_meta_cap()'s edit_post rules for
		// a site that splits the job capabilities (they are one capability by
		// default): `perm => editable` keeps other authors' jobs out without
		// edit_others_posts; a published or scheduled job needs
		// edit_published_posts; another author's private job needs
		// edit_private_posts, which one query cannot ask per author. So a
		// reader with edit_others_posts but without edit_private_posts gets
		// no private jobs at all, their own included (a known gap on sites
		// that split the job capabilities; it lists too little, never too much).
		$type = get_post_type_object( JobPostType::POST_TYPE );
		if ( $type instanceof \WP_Post_Type ) {
			if ( ! current_user_can( $type->cap->edit_published_posts ) ) {
				$statuses = array_diff( $statuses, array( 'publish', 'future' ) );
			}
			// Without edit_others_posts, perm=editable already narrows every
			// status, private included, to the reader's own jobs.
			if ( current_user_can( $type->cap->edit_others_posts ) && ! current_user_can( $type->cap->edit_private_posts ) ) {
				$statuses = array_diff( $statuses, array( 'private' ) );
			}
		}
		$statuses = array_values( $statuses );
		if ( array() === $statuses ) {
			return array(
				'items'       => array(),
				'total'       => 0,
				'page'        => $page,
				'total_pages' => 0,
			);
		}

		$args = array(
			'post_type'           => JobPostType::POST_TYPE,
			'post_status'         => $statuses,
			'perm'                => 'editable',
			'posts_per_page'      => $per_page,
			'paged'               => $page,
			'orderby'             => 'date',
			'order'               => 'DESC',
			'ignore_sticky_posts' => true,
		);

		$search = isset( $input['search'] ) && is_string( $input['search'] ) ? trim( sanitize_text_field( $input['search'] ) ) : '';
		if ( '' !== $search ) {
			$args['s'] = $search;
		}

		$query  = new \WP_Query( $args );
		$fields = $this->rest_fields();
		$items  = array();
		foreach ( $query->posts as $post ) {
			// A second check per job, in case a site narrows edit_post for
			// single jobs (map_meta_cap), which the query cannot see. Such a
			// job is still counted in `total`. The REST collection checks
			// read_post here; this list shows only jobs the reader may edit.
			if ( ! $post instanceof \WP_Post || ! current_user_can( 'edit_post', $post->ID ) ) {
				continue;
			}
			$items[] = array(
				'id'          => (int) $post->ID,
				'title'       => TermNames::plain_text( $post->post_title ),
				'status'      => (string) $post->post_status,
				'url'         => (string) get_permalink( $post ),
				'date'        => (string) mysql_to_rfc3339( $post->post_date ),
				'departments' => self::department_names( $post ),
				'location'    => self::location( $post->ID, $fields ),
			);
		}

		return array(
			'items'       => $items,
			'total'       => (int) $query->found_posts,
			'page'        => $page,
			'total_pages' => (int) $query->max_num_pages,
		);
	}

	/**
	 * Read one job.
	 *
	 * @param mixed $input Validated input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function get_job( $input = null ) {
		$post = self::job_from_input( $input );
		if ( ! $post instanceof \WP_Post ) {
			return self::not_found();
		}

		return array(
			'id'          => (int) $post->ID,
			'title'       => TermNames::plain_text( $post->post_title ),
			'status'      => (string) $post->post_status,
			'content'     => (string) $post->post_content,
			'excerpt'     => (string) $post->post_excerpt,
			'url'         => (string) get_permalink( $post ),
			'edit_url'    => (string) get_edit_post_link( $post->ID, 'raw' ),
			'date'        => (string) mysql_to_rfc3339( $post->post_date ),
			'modified'    => (string) mysql_to_rfc3339( $post->post_modified ),
			'departments' => self::department_names( $post ),
			'fields'      => $this->read_fields( $post->ID ),
		);
	}

	/**
	 * Create a draft job.
	 *
	 * @param mixed $input Validated input.
	 * @return array<string, mixed>|\WP_Error
	 */
	public function create_job_draft( $input = null ) {
		$input = is_array( $input ) ? $input : array();
		$title = isset( $input['title'] ) && is_string( $input['title'] ) ? trim( wp_strip_all_tags( $input['title'] ) ) : '';
		if ( '' === $title ) {
			return new \WP_Error(
				'rest_invalid_param',
				__( 'The job needs a title.', 'vakanssi' ),
				array( 'status' => 400 )
			);
		}
		// The text comes from an AI assistant, which a page or document it read
		// may have steered, so wp_kses_post() runs for everyone, including
		// users WordPress trusts with unfiltered HTML. It removes script and
		// iframe tags and javascript: links from the HTML. Like the REST API,
		// it leaves shortcodes alone, and in block comment attributes it strips
		// tags but keeps a bare javascript: URL. repair_markup() first: from
		// WordPress 7.2, wp_kses_post() drops all the text after an icon that
		// is not closed properly.
		$content = isset( $input['content'] ) && is_string( $input['content'] ) ? wp_kses_post( Svg::repair_markup( $input['content'] ) ) : '';
		$fields  = isset( $input['fields'] ) && is_array( $input['fields'] ) ? $input['fields'] : array();

		// Slashed as the REST controller does: wp_insert_post() and
		// update_post_meta() both unslash what they are given.
		$post_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => JobPostType::POST_TYPE,
					'post_status'  => 'draft',
					'post_title'   => $title,
					'post_content' => $content,
					'post_author'  => get_current_user_id(),
				)
			),
			true
		);
		if ( is_wp_error( $post_id ) || ! $post_id ) {
			// The insert error can carry the database's own message; never
			// pass that on.
			return new \WP_Error(
				'vakanssi_job_not_created',
				__( 'The job could not be created.', 'vakanssi' ),
				array( 'status' => 500 )
			);
		}
		$post_id = (int) $post_id;

		// In the order the fields are registered, as the REST API writes them:
		// the country goes in before the city, which files the job under a
		// location in that country (LocationTermSync::follow_written_city()).
		foreach ( $this->rest_fields() as $name => $key ) {
			if ( ! array_key_exists( $name, $fields ) || ! is_string( $fields[ $name ] ) ) {
				continue;
			}
			if ( ! current_user_can( 'edit_post_meta', $post_id, $key ) ) {
				wp_delete_post( $post_id, true );
				return new \WP_Error(
					'rest_cannot_update',
					__( 'Sorry, you are not allowed to set these job details.', 'vakanssi' ),
					array( 'status' => rest_authorization_required_code() )
				);
			}
			update_post_meta( $post_id, $key, wp_slash( $fields[ $name ] ) );
		}

		$post = get_post( $post_id );

		return array(
			'id'       => $post_id,
			'title'    => $post instanceof \WP_Post ? TermNames::plain_text( $post->post_title ) : $title,
			'status'   => (string) get_post_status( $post_id ),
			'edit_url' => (string) get_edit_post_link( $post_id, 'raw' ),
			'url'      => (string) get_permalink( $post_id ),
		);
	}

	// Helpers.

	/**
	 * Field name => meta key, in the order JobFields registers them, for every
	 * job field the REST API exposes. A field registered with `show_in_rest`
	 * off is left out by construction, whatever this map says.
	 *
	 * @return array<string, string>
	 */
	private function rest_fields() {
		$map = array(
			'workplace'        => JobFields::META_WORKPLACE,
			'location_label'   => JobFields::META_DISPLAY_LABEL,
			'street'           => JobFields::META_STREET,
			'country'          => JobFields::META_COUNTRY,
			'locality'         => JobFields::META_LOCALITY,
			'region'           => JobFields::META_REGION,
			'postal_code'      => JobFields::META_POSTAL,
			'remote_countries' => JobFields::META_REMOTE_COUNTRIES,
			'salary_mode'      => JobFields::META_SALARY_MODE,
			'salary_min'       => JobFields::META_SALARY_MIN,
			'salary_max'       => JobFields::META_SALARY_MAX,
			'salary_currency'  => JobFields::META_SALARY_CURRENCY,
			'salary_unit'      => JobFields::META_SALARY_UNIT,
			'employment_types' => JobFields::META_EMPLOYMENT,
			'valid_through'    => JobFields::META_VALID_THROUGH,
			'apply_url'        => JobFields::META_APPLY_URL,
			'identifier'       => JobFields::META_IDENTIFIER,
		);

		$registered = get_registered_meta_keys( 'post', JobPostType::POST_TYPE );
		$out        = array();
		foreach ( $map as $name => $key ) {
			if ( ! empty( $registered[ $key ]['show_in_rest'] ) ) {
				$out[ $name ] = $key;
			}
		}

		return $out;
	}

	/**
	 * A job's REST-visible fields, as the REST API prepares them.
	 *
	 * @param int $post_id Job ID.
	 * @return array<string, string>
	 */
	private function read_fields( $post_id ) {
		$registered = get_registered_meta_keys( 'post', JobPostType::POST_TYPE );
		$out        = array();
		foreach ( $this->rest_fields() as $name => $key ) {
			$value = get_post_meta( $post_id, $key, true );
			$value = is_scalar( $value ) ? (string) $value : '';
			$rest  = $registered[ $key ]['show_in_rest'];
			if ( is_array( $rest ) && isset( $rest['prepare_callback'] ) && is_callable( $rest['prepare_callback'] ) ) {
				$value = call_user_func( $rest['prepare_callback'], $value, null, $rest );
				$value = is_scalar( $value ) ? (string) $value : '';
			}
			$out[ $name ] = $value;
		}

		return $out;
	}

	/**
	 * The job an input's `id` names, or null when it names anything else.
	 *
	 * @param mixed $input Ability input.
	 * @return \WP_Post|null
	 */
	private static function job_from_input( $input ) {
		$id = is_array( $input ) && isset( $input['id'] ) && is_numeric( $input['id'] ) ? (int) $input['id'] : 0;
		if ( $id <= 0 ) {
			return null;
		}
		$post = get_post( $id );

		return $post instanceof \WP_Post && JobPostType::POST_TYPE === $post->post_type ? $post : null;
	}

	/**
	 * The REST API's own answer for an ID that is not a job.
	 *
	 * @return \WP_Error
	 */
	private static function not_found() {
		return new \WP_Error(
			'rest_post_invalid_id',
			__( 'No job has this ID.', 'vakanssi' ),
			array( 'status' => 404 )
		);
	}

	/**
	 * Department names of a job, as plain text.
	 *
	 * @param \WP_Post $post Job.
	 * @return string[]
	 */
	private static function department_names( \WP_Post $post ) {
		$terms = get_the_terms( $post, JobTaxonomies::DEPARTMENT );
		if ( ! is_array( $terms ) ) {
			return array();
		}
		$names = array();
		foreach ( $terms as $term ) {
			if ( $term instanceof \WP_Term ) {
				$names[] = TermNames::plain_text( $term->name );
			}
		}

		return $names;
	}

	/**
	 * The location a job shows: its location label, else its city, each only
	 * while the REST API exposes it.
	 *
	 * @param int                   $post_id Job ID.
	 * @param array<string, string> $fields  {@see self::rest_fields()}.
	 * @return string
	 */
	private static function location( $post_id, array $fields ) {
		foreach ( array( 'location_label', 'locality' ) as $name ) {
			if ( ! isset( $fields[ $name ] ) ) {
				continue;
			}
			$value = get_post_meta( $post_id, $fields[ $name ], true );
			$value = is_scalar( $value ) ? TermNames::plain_text( (string) $value ) : '';
			if ( '' !== $value ) {
				return $value;
			}
		}

		return '';
	}

	// Schemas. Objects take no property they do not list.

	/**
	 * Input of list-jobs.
	 *
	 * @return array<string, mixed>
	 */
	private function list_input_schema() {
		return array(
			'type'                 => 'object',
			'default'              => array(),
			'additionalProperties' => false,
			'properties'           => array(
				'status'   => array(
					'type'        => 'string',
					'enum'        => self::LIST_STATUSES,
					'description' => __( 'Only jobs with this status. Leave out for all of them.', 'vakanssi' ),
				),
				'search'   => array(
					'type'        => 'string',
					'maxLength'   => 200,
					'description' => __( 'Words to search for in the job title and description.', 'vakanssi' ),
				),
				'page'     => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'maximum'     => 1000,
					'description' => __( 'Page of results, starting at 1.', 'vakanssi' ),
				),
				'per_page' => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'maximum'     => self::MAX_PER_PAGE,
					'description' => __( 'Jobs per page, 20 when left out.', 'vakanssi' ),
				),
			),
		);
	}

	/**
	 * Output of list-jobs.
	 *
	 * @return array<string, mixed>
	 */
	private function list_output_schema() {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'items', 'total', 'page', 'total_pages' ),
			'properties'           => array(
				'items'       => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'additionalProperties' => false,
						'required'             => array( 'id', 'title', 'status', 'url', 'date', 'departments', 'location' ),
						'properties'           => array(
							'id'          => array( 'type' => 'integer' ),
							'title'       => array( 'type' => 'string' ),
							'status'      => array( 'type' => 'string' ),
							'url'         => array( 'type' => 'string' ),
							'date'        => array( 'type' => 'string' ),
							'departments' => array(
								'type'  => 'array',
								'items' => array( 'type' => 'string' ),
							),
							'location'    => array( 'type' => 'string' ),
						),
					),
				),
				'total'       => array( 'type' => 'integer' ),
				'page'        => array( 'type' => 'integer' ),
				'total_pages' => array( 'type' => 'integer' ),
			),
		);
	}

	/**
	 * Input of get-job.
	 *
	 * @return array<string, mixed>
	 */
	private function get_input_schema() {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'id' ),
			'properties'           => array(
				'id' => array(
					'type'        => 'integer',
					'minimum'     => 1,
					'description' => __( 'The job ID.', 'vakanssi' ),
				),
			),
		);
	}

	/**
	 * Output of get-job.
	 *
	 * @return array<string, mixed>
	 */
	private function get_output_schema() {
		$fields = array();
		foreach ( array_keys( $this->field_input_properties() ) as $name ) {
			$fields[ $name ] = array( 'type' => 'string' );
		}

		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'id', 'title', 'status', 'content', 'excerpt', 'url', 'edit_url', 'date', 'modified', 'departments', 'fields' ),
			'properties'           => array(
				'id'          => array( 'type' => 'integer' ),
				'title'       => array( 'type' => 'string' ),
				'status'      => array( 'type' => 'string' ),
				'content'     => array(
					'type'        => 'string',
					'description' => __( 'The job description as stored, which can hold block markup.', 'vakanssi' ),
				),
				'excerpt'     => array( 'type' => 'string' ),
				'url'         => array( 'type' => 'string' ),
				'edit_url'    => array( 'type' => 'string' ),
				'date'        => array( 'type' => 'string' ),
				'modified'    => array( 'type' => 'string' ),
				'departments' => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'fields'      => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => $fields,
				),
			),
		);
	}

	/**
	 * Input of create-job-draft. There is no status: the job is always a draft.
	 *
	 * @return array<string, mixed>
	 */
	private function create_input_schema() {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'title' ),
			'properties'           => array(
				'title'   => array(
					'type'        => 'string',
					'minLength'   => 1,
					'maxLength'   => 200,
					'description' => __( 'The job title, as plain text.', 'vakanssi' ),
				),
				'content' => array(
					'type'        => 'string',
					'maxLength'   => 20000,
					'description' => __( 'The job description. Basic HTML is kept; script tags and unsafe links are removed.', 'vakanssi' ),
				),
				'fields'  => array(
					'type'                 => 'object',
					'additionalProperties' => false,
					'properties'           => $this->field_input_properties(),
					'description'          => __( 'Job details. Each one left out stays empty.', 'vakanssi' ),
				),
			),
		);
	}

	/**
	 * Output of create-job-draft.
	 *
	 * @return array<string, mixed>
	 */
	private function create_output_schema() {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'required'             => array( 'id', 'title', 'status', 'edit_url', 'url' ),
			'properties'           => array(
				'id'       => array( 'type' => 'integer' ),
				'title'    => array( 'type' => 'string' ),
				'status'   => array(
					'type' => 'string',
					'enum' => array( 'draft' ),
				),
				'edit_url' => array( 'type' => 'string' ),
				'url'      => array( 'type' => 'string' ),
			),
		);
	}

	/**
	 * Schema of each job field the REST API exposes. Every value is a string,
	 * as each is registered; the field's own sanitizer cleans it on save.
	 *
	 * Built from the fixed list, not from the registered meta: the registry
	 * can be built while `init` is still running, before JobFields registers
	 * its meta. Reads and writes still go through {@see self::rest_fields()},
	 * so a field taken out of the REST API is neither read nor written.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function field_input_properties() {
		$text = static function ( $max, $description ) {
			return array(
				'type'        => 'string',
				'maxLength'   => $max,
				'description' => $description,
			);
		};
		$pick = static function ( array $values, $description ) {
			return array(
				'type'        => 'string',
				'enum'        => array_values( array_map( 'strval', array_keys( $values ) ) ),
				'description' => $description,
			);
		};

		$all = array(
			'workplace'        => $pick( JobFields::workplace_types(), __( 'Where the work happens.', 'vakanssi' ) ),
			'location_label'   => $text( 200, __( 'The location as candidates see it, such as "Berlin or remote".', 'vakanssi' ) ),
			'street'           => $text( 200, __( 'Street address.', 'vakanssi' ) ),
			'country'          => array(
				'type'        => 'string',
				'pattern'     => '^([A-Za-z]{2})?$',
				'description' => __( 'Two-letter country code, such as DE.', 'vakanssi' ),
			),
			'locality'         => $text( 200, __( 'City.', 'vakanssi' ) ),
			'region'           => $text( 200, __( 'State or region.', 'vakanssi' ) ),
			'postal_code'      => $text( 40, __( 'Postal code.', 'vakanssi' ) ),
			'remote_countries' => $text( 1000, __( 'For remote work: two-letter codes of the countries candidates may live in, comma-separated.', 'vakanssi' ) ),
			'salary_mode'      => $pick( JobFields::salary_modes(), __( 'Whether the salary is hidden, one amount or a range.', 'vakanssi' ) ),
			'salary_min'       => $text( 40, __( 'Salary amount, or the low end of the range.', 'vakanssi' ) ),
			'salary_max'       => $text( 40, __( 'High end of the salary range.', 'vakanssi' ) ),
			'salary_currency'  => array(
				'type'        => 'string',
				'pattern'     => '^([A-Za-z]{3})?$',
				'description' => __( 'Three-letter currency code, such as EUR.', 'vakanssi' ),
			),
			'salary_unit'      => $pick( JobFields::salary_units(), __( 'The period one salary amount covers.', 'vakanssi' ) ),
			'employment_types' => $text(
				200,
				/* translators: %s: the accepted values, comma-separated. */
				sprintf( __( 'Comma-separated, from: %s.', 'vakanssi' ), implode( ', ', array_keys( JobFields::employment_types() ) ) )
			),
			'valid_through'    => array(
				'type'        => 'string',
				'pattern'     => '^([0-9]{4}-[0-9]{2}-[0-9]{2})?$',
				'description' => __( 'Closing date as YYYY-MM-DD. Leave empty for no closing date.', 'vakanssi' ),
			),
			'apply_url'        => $text( 2000, __( 'An outside page where candidates apply instead of the built-in form.', 'vakanssi' ) ),
			'identifier'       => $text( 100, __( 'Your own reference for the job, such as a requisition number.', 'vakanssi' ) ),
		);

		return $all;
	}
}
