<?php
/**
 * "Job Listings" Gutenberg block — a no-build editor shell over [vakanssi_jobs].
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs;

use Vakanssi\Support\Svg;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the vakanssi/jobs dynamic block. The block owns no rendering logic:
 * its render callback maps the block attributes onto the shortcode-atts shape and
 * delegates to the shared {@see Shortcodes::board_html()} — so the front-end HTML
 * is identical to the [vakanssi_jobs] shortcode.
 *
 * The editor UI (assets/js/blocks/jobs.js) is build-free vanilla JS. Because the
 * Location taxonomy is not exposed in the REST API, both taxonomies' terms are
 * localized into the editor script instead of fetched from the core data store.
 */
final class JobsBlock {

	/**
	 * The editor script handle, matching block.json's editorScript.
	 */
	const SCRIPT = 'vakanssi-jobs-block';

	/**
	 * Shared jobs renderer (the same instance that backs the shortcode).
	 *
	 * @var Shortcodes
	 */
	private $shortcodes;

	/**
	 * Constructor.
	 *
	 * @param Shortcodes $shortcodes Shared jobs renderer.
	 */
	public function __construct( Shortcodes $shortcodes ) {
		$this->shortcodes = $shortcodes;
	}

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'init', array( $this, 'register_block' ), 20 );
		add_filter( 'block_categories_all', array( $this, 'register_category' ) );
	}

	/**
	 * Register the editor script and the dynamic block. Runs at init priority 20 so
	 * the job taxonomies (registered at the default priority) already exist when we
	 * read their terms for the editor pickers.
	 *
	 * @return void
	 */
	public function register_block() {
		$script = VAKANSSI_PLUGIN_DIR . 'assets/js/blocks/jobs.js';

		wp_register_script(
			self::SCRIPT,
			VAKANSSI_PLUGIN_URL . 'assets/js/blocks/jobs.js',
			array( 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-i18n' ),
			file_exists( $script ) ? (string) filemtime( $script ) : VAKANSSI_VERSION,
			true
		);
		wp_set_script_translations( self::SCRIPT, 'vakanssi', VAKANSSI_PLUGIN_DIR . 'languages' );

		// The term lists only matter in the editor; skip the queries elsewhere.
		if ( is_admin() ) {
			wp_localize_script(
				self::SCRIPT,
				'VakanssiJobsBlock',
				array(
					'departments' => $this->term_choices( JobTaxonomies::DEPARTMENT ),
					'locations'   => $this->term_choices( JobTaxonomies::LOCATION ),
				)
			);
		}

		register_block_type(
			VAKANSSI_PLUGIN_DIR . 'blocks/jobs',
			array( 'render_callback' => array( $this, 'render' ) )
		);
	}

	/**
	 * Add a "Vakanssi" category to the block inserter so the block is easy to find.
	 *
	 * @param array<int, array<string, mixed>> $categories Registered block categories.
	 * @return array<int, array<string, mixed>>
	 */
	public function register_category( $categories ) {
		foreach ( $categories as $category ) {
			if ( isset( $category['slug'] ) && 'vakanssi' === $category['slug'] ) {
				return $categories;
			}
		}

		$categories[] = array(
			'slug'  => 'vakanssi',
			'title' => __( 'Vakanssi', 'vakanssi' ),
		);

		return $categories;
	}

	/**
	 * Render callback: map block attributes to shortcode attributes and delegate to
	 * the shared renderer, wrapped so block alignment (wide/full) applies.
	 *
	 * @param array<string, mixed> $attributes Block attributes (defaults from block.json).
	 * @return string
	 */
	public function render( $attributes ) {
		$attributes = is_array( $attributes ) ? $attributes : array();

		$atts = array(
			'layout'          => isset( $attributes['layout'] ) ? (string) $attributes['layout'] : 'list',
			'limit'           => isset( $attributes['limit'] ) ? (int) $attributes['limit'] : 20,
			'paginate'        => $this->bool_att( $attributes, 'paginate', true ),
			'orderby'         => isset( $attributes['orderby'] ) ? (string) $attributes['orderby'] : 'date',
			'order'           => isset( $attributes['order'] ) ? (string) $attributes['order'] : 'DESC',
			'filters'         => $this->filters_att( $attributes ),
			'show_location'   => $this->bool_att( $attributes, 'showLocation', true ),
			'show_type'       => $this->bool_att( $attributes, 'showType', true ),
			'include_expired' => $this->bool_att( $attributes, 'includeExpired', false ),
			'department'      => $this->slug_att( $attributes, 'department' ),
			'location'        => $this->slug_att( $attributes, 'location' ),
		);

		// The block yields to the paginated main query only when it isn't
		// customized -- a customized block is a curated list, even on the
		// archive. "Customized" means ANY query-shaping attribute departs
		// from its default: department/location narrowing, a non-default
		// limit/orderby/order, or include_expired. Presentation-only atts
		// (layout, filters, show_*, empty_message, paginate) never affect
		// this -- they don't change which jobs get selected. Compare the
		// RESOLVED atts (after mapping) against those defaults.
		$is_unfiltered_query = '' === $atts['department']
			&& '' === $atts['location']
			&& 20 === $atts['limit']
			&& 'date' === $atts['orderby']
			&& 'DESC' === $atts['order']
			&& 'true' !== $atts['include_expired'];

		if ( is_post_type_archive( JobPostType::POST_TYPE ) && $is_unfiltered_query ) {
			$atts['archive'] = 'main';
		}

		// board_html(), not render_jobs(): the same markup, escaped once here
		// with the same allowlist rather than twice. WordPress prints a render
		// callback's return value as is, and the board carries filter output
		// (vakanssi/jobs/empty_state). get_block_wrapper_attributes() is core's
		// own escaped attribute string.
		$board = wp_kses( Svg::strip_unsafe_elements( $this->shortcodes->board_html( $atts ) ), Svg::board() );

		return '<div ' . get_block_wrapper_attributes() . '>' . $board . '</div>';
	}

	/**
	 * Collapse the block's two filter settings into the shortcode's `filters`.
	 *
	 * "Show search & filters" is the master switch; `filterControls` picks which
	 * of them appear.
	 *
	 * Backward compatibility for content saved before `filterControls` existed
	 * rests on **block.json's default being all four controls**: WP_Block merges
	 * block-type defaults into the attributes before calling a render callback,
	 * so legacy markup arrives here already carrying the full list. Narrowing
	 * that default would silently strip the bar from every published careers
	 * page — the default is the contract, not this method.
	 *
	 * The isset() guard is belt-and-braces only — with the merge in place the
	 * key is always present — but it keeps a missing key meaning "all" rather
	 * than the "none" a plain cast would produce, which is the failure worth
	 * being paranoid about.
	 *
	 * Names are passed through as typed; Shortcodes::resolve_bar_controls() is
	 * the single place that validates them.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @return string The `filters` shortcode attribute.
	 */
	private function filters_att( array $attributes ) {
		if ( 'true' !== $this->bool_att( $attributes, 'filters', true ) ) {
			return 'false';
		}

		if ( ! isset( $attributes['filterControls'] ) || ! is_array( $attributes['filterControls'] ) ) {
			return 'true';
		}

		$controls = array_filter( array_map( 'strval', $attributes['filterControls'] ) );

		return $controls ? implode( ',', $controls ) : 'false';
	}

	/**
	 * Normalize a boolean block attribute to the 'true'/'false' string the shortcode
	 * expects.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @param string               $key        Attribute key.
	 * @param bool                 $fallback   Value when the attribute is unset.
	 * @return string
	 */
	private function bool_att( array $attributes, $key, $fallback ) {
		$value = isset( $attributes[ $key ] ) ? wp_validate_boolean( $attributes[ $key ] ) : $fallback;

		return $value ? 'true' : 'false';
	}

	/**
	 * Join a term-slug array attribute into the comma-separated string the shortcode
	 * expects.
	 *
	 * @param array<string, mixed> $attributes Block attributes.
	 * @param string               $key        Attribute key.
	 * @return string
	 */
	private function slug_att( array $attributes, $key ) {
		if ( empty( $attributes[ $key ] ) || ! is_array( $attributes[ $key ] ) ) {
			return '';
		}

		return implode( ',', array_map( 'sanitize_title', $attributes[ $key ] ) );
	}

	/**
	 * Term choices (label + slug) for an editor picker.
	 *
	 * Labels have to be UNIQUE, not merely correct. The picker is a
	 * FormTokenField: it stores slugs, displays labels, and hands back a list of
	 * label strings on every keystroke, which the editor script maps back to
	 * slugs. Both job taxonomies are hierarchical, and WordPress only requires a
	 * name to be unique among siblings, so "Engineering" under EMEA and
	 * "Engineering" under APAC are two terms with one name. Given two identical
	 * labels the reverse map has one entry, and the moment the field is touched
	 * one slug is rewritten into the other and the second is dropped, with the
	 * token on screen still reading "Engineering".
	 *
	 * So a name that collides is qualified with its ancestors, "EMEA /
	 * Engineering", which WordPress does guarantee to be unique: two terms with
	 * the same full path would need the same name under the same parent, and
	 * wp_insert_term() refuses that. A name that does not collide is left alone,
	 * because path-qualifying every term in a hierarchy is a house style, not a
	 * fix.
	 *
	 * @param string $taxonomy Taxonomy name.
	 * @return array<int, array<string, string>>
	 */
	public function term_choices( $taxonomy ) {
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
			)
		);

		if ( is_wp_error( $terms ) ) {
			return array();
		}

		$seen = array();
		foreach ( $terms as $term ) {
			$seen[ $term->name ] = isset( $seen[ $term->name ] ) ? $seen[ $term->name ] + 1 : 1;
		}

		$choices = array();
		foreach ( $terms as $term ) {
			$label = $seen[ $term->name ] > 1 ? $this->term_path( $term, $taxonomy ) : $term->name;

			// Term names are stored HTML-encoded, and the block editor renders
			// and searches this label as plain text: "R&amp;D" showed, and
			// typing "R&D" found nothing.
			$choices[] = array(
				'label' => TermNames::plain_text( $label ),
				'value' => $term->slug,
			);
		}

		return $choices;
	}

	/**
	 * A term's ancestor path, outermost first.
	 *
	 * @param \WP_Term $term     Term to describe.
	 * @param string   $taxonomy Taxonomy name.
	 * @return string
	 */
	private function term_path( $term, $taxonomy ) {
		$names     = array( $term->name );
		$ancestors = get_ancestors( $term->term_id, $taxonomy, 'taxonomy' );

		foreach ( $ancestors as $ancestor_id ) {
			$ancestor = get_term( $ancestor_id, $taxonomy );
			if ( $ancestor instanceof \WP_Term ) {
				array_unshift( $names, $ancestor->name );
			}
		}

		return implode( ' / ', $names );
	}
}
