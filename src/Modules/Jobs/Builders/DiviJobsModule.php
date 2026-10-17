<?php
/**
 * Divi Builder "Vakanssi Jobs" module.
 *
 * IMPORTANT: this file extends ET_Builder_Module and therefore must only ever
 * be loaded from BuilderIntegrations::register_divi_module(), inside the
 * `et_builder_ready` hook and behind a class_exists( 'ET_Builder_Module' )
 * guard. Do not reference this class anywhere that could trigger the
 * autoloader on a site without Divi.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs\Builders;

use Vakanssi\Support\Svg;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Minimal viable Divi module over `[vakanssi_jobs]`.
 *
 * Scope decision: this is deliberately the PHP-only module pattern —
 * `$vb_support = 'off'` — because full Visual Builder support requires the
 * Divi extension scaffold (a React component per module plus a JS build
 * pipeline), which is not worth shipping for a shortcode shell. Consequences:
 *
 * - Front end renders fully (identical HTML to the shortcode/block).
 * - The module is insertable and all settings below are editable in the
 *   builder's settings modal / wireframe mode.
 * - On the Visual Builder canvas the module body shows Divi's standard
 *   "no Visual Builder support" placeholder instead of a live preview.
 *
 * Field values map 1:1 onto the shortcode attributes via ShortcodeComposer
 * (Divi's yes/no buttons produce 'on'/'off', which the composer normalizes).
 */
class DiviJobsModule extends \ET_Builder_Module {

	/**
	 * Module shortcode slug in Divi's registry.
	 *
	 * Divi registers every module slug as a shortcode, so this must never equal
	 * the plugin's own `[vakanssi_jobs]` tag: that would replace its handler and
	 * render() would then call itself through do_shortcode().
	 *
	 * @var string
	 */
	public $slug = 'vakanssi_divi_jobs';

	/**
	 * PHP-only module: render on the front end, placeholder in the Visual Builder.
	 *
	 * @var string
	 */
	public $vb_support = 'off';

	/**
	 * Module setup (Divi calls this from the parent constructor).
	 *
	 * @return void
	 */
	public function init() {
		$this->name = esc_html__( 'Vakanssi Jobs', 'vakanssi' );
	}

	/**
	 * Settings fields mirroring the [vakanssi_jobs] shortcode attributes.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function get_fields() {
		return array(
			'layout'         => array(
				'label'           => esc_html__( 'Layout', 'vakanssi' ),
				'type'            => 'select',
				'option_category' => 'layout',
				'options'         => array(
					'list' => esc_html__( 'List', 'vakanssi' ),
					'grid' => esc_html__( 'Grid', 'vakanssi' ),
				),
				'default'         => 'list',
				'toggle_slug'     => 'main_content',
			),
			'limit'          => array(
				'label'           => esc_html__( 'Number of jobs', 'vakanssi' ),
				'type'            => 'text',
				'option_category' => 'basic_option',
				'default'         => '20',
				'description'     => esc_html__( 'Jobs per page, or the maximum shown when Paginate is off.', 'vakanssi' ),
				'toggle_slug'     => 'main_content',
			),
			'paginate'       => array(
				'label'           => esc_html__( 'Paginate', 'vakanssi' ),
				'type'            => 'yes_no_button',
				'option_category' => 'configuration',
				'options'         => array(
					'on'  => esc_html__( 'Yes', 'vakanssi' ),
					'off' => esc_html__( 'No', 'vakanssi' ),
				),
				'default'         => 'on',
				'description'     => esc_html__( 'Split the list into pages of the size above. Turn off for a short teaser.', 'vakanssi' ),
				'toggle_slug'     => 'main_content',
			),
			'department'     => array(
				'label'           => esc_html__( 'Departments', 'vakanssi' ),
				'type'            => 'text',
				'option_category' => 'basic_option',
				'default'         => '',
				'description'     => esc_html__( 'Comma-separated department slugs. Leave empty for all.', 'vakanssi' ),
				'toggle_slug'     => 'main_content',
			),
			'location'       => array(
				'label'           => esc_html__( 'Locations', 'vakanssi' ),
				'type'            => 'text',
				'option_category' => 'basic_option',
				'default'         => '',
				'description'     => esc_html__( 'Comma-separated location slugs. Leave empty for all.', 'vakanssi' ),
				'toggle_slug'     => 'main_content',
			),
			'filters'        => array(
				'label'           => esc_html__( 'Show filters', 'vakanssi' ),
				'type'            => 'yes_no_button',
				'option_category' => 'configuration',
				'options'         => array(
					'on'  => esc_html__( 'Yes', 'vakanssi' ),
					'off' => esc_html__( 'No', 'vakanssi' ),
				),
				'default'         => 'on',
				'toggle_slug'     => 'elements',
			),
			'show_location'  => array(
				'label'           => esc_html__( 'Show location', 'vakanssi' ),
				'type'            => 'yes_no_button',
				'option_category' => 'configuration',
				'options'         => array(
					'on'  => esc_html__( 'Yes', 'vakanssi' ),
					'off' => esc_html__( 'No', 'vakanssi' ),
				),
				'default'         => 'on',
				'toggle_slug'     => 'elements',
			),
			'show_type'      => array(
				'label'           => esc_html__( 'Show employment type', 'vakanssi' ),
				'type'            => 'yes_no_button',
				'option_category' => 'configuration',
				'options'         => array(
					'on'  => esc_html__( 'Yes', 'vakanssi' ),
					'off' => esc_html__( 'No', 'vakanssi' ),
				),
				'default'         => 'on',
				'toggle_slug'     => 'elements',
			),
			'show_workplace' => array(
				'label'           => esc_html__( 'Show workplace (remote/hybrid/on-site)', 'vakanssi' ),
				'type'            => 'yes_no_button',
				'option_category' => 'configuration',
				'options'         => array(
					'on'  => esc_html__( 'Yes', 'vakanssi' ),
					'off' => esc_html__( 'No', 'vakanssi' ),
				),
				'default'         => 'on',
				'toggle_slug'     => 'elements',
			),
			'empty_message'  => array(
				'label'           => esc_html__( 'Empty-state message', 'vakanssi' ),
				'type'            => 'text',
				'option_category' => 'basic_option',
				'default'         => '',
				'description'     => esc_html__( 'Shown when no jobs match. Leave empty for the default message.', 'vakanssi' ),
				'toggle_slug'     => 'main_content',
			),
		);
	}

	/**
	 * Settings-modal toggles grouping the fields above.
	 *
	 * @return array<string, mixed>
	 */
	public function get_settings_modal_toggles() {
		return array(
			'general' => array(
				'toggles' => array(
					'main_content' => esc_html__( 'Job Listings', 'vakanssi' ),
					'elements'     => esc_html__( 'Elements', 'vakanssi' ),
				),
			),
		);
	}

	/**
	 * Front-end output: compose the shortcode from the module props and let
	 * the shared shortcode renderer do the work.
	 *
	 * @param array<string, mixed> $unprocessed_props Raw module props.
	 * @param string|null          $content           Module content (unused).
	 * @param string               $render_slug       Slug being rendered (unused).
	 * @return string
	 */
	public function render( $unprocessed_props, $content = null, $render_slug = '' ) {
		$props = is_array( $this->props ) ? $this->props : array();

		// Through do_shortcode() on purpose, so a site that replaced
		// [vakanssi_jobs] or filters do_shortcode_tag gets its markup here too.
		// The shortcode escapes its own board; Divi prints what render()
		// returns as is, so the result is escaped again here: this outer pass
		// is the only escape for whatever a replaced shortcode or a
		// do_shortcode_tag filter returns.
		return wp_kses(
			Svg::strip_unsafe_elements( do_shortcode( ShortcodeComposer::shortcode_from_settings( $props ) ) ),
			Svg::board()
		);
	}
}
