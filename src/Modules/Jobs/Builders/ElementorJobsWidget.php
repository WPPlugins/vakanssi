<?php
/**
 * Elementor "Vakanssi Jobs" widget.
 *
 * IMPORTANT: this file extends \Elementor\Widget_Base and therefore must only
 * ever be loaded from BuilderIntegrations::register_elementor_widget(), inside
 * the `elementor/widgets/register` hook and behind an Elementor presence
 * check. Do not reference this class anywhere that could trigger the
 * autoloader on a site without Elementor.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs\Builders;

use Elementor\Controls_Manager;
use Vakanssi\Support\Svg;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A thin Elementor shell over `[vakanssi_jobs]`: the controls mirror the
 * shortcode attributes, and render() delegates to ShortcodeComposer +
 * do_shortcode() so the front-end HTML is identical to the shortcode and the
 * Gutenberg block.
 */
class ElementorJobsWidget extends \Elementor\Widget_Base {

	/**
	 * Widget slug.
	 *
	 * @return string
	 */
	public function get_name() {
		return 'vakanssi-jobs';
	}

	/**
	 * Widget title shown in the Elementor panel.
	 *
	 * @return string
	 */
	public function get_title() {
		return __( 'Vakanssi Jobs', 'vakanssi' );
	}

	/**
	 * Panel icon.
	 *
	 * @return string
	 */
	public function get_icon() {
		return 'eicon-post-list';
	}

	/**
	 * Widget categories.
	 *
	 * @return string[]
	 */
	public function get_categories() {
		return array( 'vakanssi' );
	}

	/**
	 * Search keywords in the widget panel.
	 *
	 * @return string[]
	 */
	public function get_keywords() {
		return array( 'jobs', 'careers', 'vacancies', 'hiring', 'vakanssi' );
	}

	/**
	 * Stylesheet Elementor must load whenever this widget is on the page — the
	 * editor preview as well as the live page. Enqueuing inside render() alone
	 * never reaches Elementor's editor iframe (it renders widgets by Ajax after
	 * the frame's head is printed), which is why the listing showed unstyled in
	 * the editor. Declaring the dependency here loads it in both contexts.
	 *
	 * @return string[]
	 */
	public function get_style_depends() {
		return array( 'vakanssi-careers' );
	}

	/**
	 * Script Elementor must load in both the editor preview and the live page
	 * (powers the listing's search/filter controls).
	 *
	 * @return string[]
	 */
	public function get_script_depends() {
		return array( 'vakanssi-careers' );
	}

	/**
	 * Controls mirroring the [vakanssi_jobs] shortcode attributes.
	 *
	 * @return void
	 */
	protected function register_controls() {
		$this->start_controls_section(
			'section_jobs',
			array(
				'label' => __( 'Job Listings', 'vakanssi' ),
				'tab'   => Controls_Manager::TAB_CONTENT,
			)
		);

		$this->add_control(
			'layout',
			array(
				'label'   => __( 'Layout', 'vakanssi' ),
				'type'    => Controls_Manager::SELECT,
				'default' => 'list',
				'options' => array(
					'list' => __( 'List', 'vakanssi' ),
					'grid' => __( 'Grid', 'vakanssi' ),
				),
			)
		);

		$this->add_control(
			'limit',
			array(
				'label'       => __( 'Number of jobs', 'vakanssi' ),
				'type'        => Controls_Manager::NUMBER,
				'default'     => 20,
				'min'         => 1,
				'max'         => 100,
				'step'        => 1,
				'description' => __( 'Jobs per page, or the maximum shown when Paginate is off.', 'vakanssi' ),
			)
		);

		$this->add_control(
			'paginate',
			array(
				'label'       => __( 'Paginate', 'vakanssi' ),
				'type'        => Controls_Manager::SWITCHER,
				'label_on'    => __( 'Yes', 'vakanssi' ),
				'label_off'   => __( 'No', 'vakanssi' ),
				'default'     => 'yes',
				'description' => __( 'Split the list into pages of the size above. Turn off for a short teaser.', 'vakanssi' ),
			)
		);

		$this->add_control(
			'department',
			array(
				'label'       => __( 'Departments', 'vakanssi' ),
				'type'        => Controls_Manager::TEXT,
				'default'     => '',
				'description' => __( 'Comma-separated department slugs. Leave empty for all.', 'vakanssi' ),
			)
		);

		$this->add_control(
			'location',
			array(
				'label'       => __( 'Locations', 'vakanssi' ),
				'type'        => Controls_Manager::TEXT,
				'default'     => '',
				'description' => __( 'Comma-separated location slugs. Leave empty for all.', 'vakanssi' ),
			)
		);

		$this->add_control(
			'filters',
			array(
				'label'     => __( 'Show filters', 'vakanssi' ),
				'type'      => Controls_Manager::SWITCHER,
				'label_on'  => __( 'Yes', 'vakanssi' ),
				'label_off' => __( 'No', 'vakanssi' ),
				'default'   => 'yes',
			)
		);

		// Which controls the bar shows. Only offered while the bar itself is on,
		// so the two settings cannot contradict each other on screen.
		//
		// Defaults to all four rather than to an empty box, so clearing it means
		// the same thing here as unchecking every box does in the Gutenberg
		// block — none. An empty default would have had to mean "all", and the
		// same input would then produce opposite results in the two editors.
		// Widgets saved before this control existed pick up this default, since
		// Elementor merges control defaults into the settings it returns.
		$this->add_control(
			'filter_controls',
			array(
				'label'       => __( 'Filter controls', 'vakanssi' ),
				'type'        => Controls_Manager::SELECT2,
				'multiple'    => true,
				'default'     => array( 'search', 'department', 'remote', 'sort' ),
				'options'     => array(
					'search'     => __( 'Search box', 'vakanssi' ),
					'department' => __( 'Team picker', 'vakanssi' ),
					'remote'     => __( 'Remote only toggle', 'vakanssi' ),
					'sort'       => __( 'Sort', 'vakanssi' ),
				),
				'description' => __( 'The team picker only appears when the listing spans more than one team.', 'vakanssi' ),
				'condition'   => array( 'filters' => 'yes' ),
			)
		);

		$this->add_control(
			'show_location',
			array(
				'label'     => __( 'Show location', 'vakanssi' ),
				'type'      => Controls_Manager::SWITCHER,
				'label_on'  => __( 'Yes', 'vakanssi' ),
				'label_off' => __( 'No', 'vakanssi' ),
				'default'   => 'yes',
			)
		);

		$this->add_control(
			'show_type',
			array(
				'label'     => __( 'Show employment type', 'vakanssi' ),
				'type'      => Controls_Manager::SWITCHER,
				'label_on'  => __( 'Yes', 'vakanssi' ),
				'label_off' => __( 'No', 'vakanssi' ),
				'default'   => 'yes',
			)
		);

		$this->add_control(
			'show_workplace',
			array(
				'label'     => __( 'Show workplace badge (Remote / Hybrid)', 'vakanssi' ),
				'type'      => Controls_Manager::SWITCHER,
				'label_on'  => __( 'Yes', 'vakanssi' ),
				'label_off' => __( 'No', 'vakanssi' ),
				'default'   => 'yes',
			)
		);

		$this->add_control(
			'empty_message',
			array(
				'label'       => __( 'Empty-state message', 'vakanssi' ),
				'type'        => Controls_Manager::TEXT,
				'default'     => '',
				'description' => __( 'Shown when no jobs match. Leave empty for the default message.', 'vakanssi' ),
			)
		);

		$this->end_controls_section();
	}

	/**
	 * Front-end (and editor preview) output: compose the shortcode from the
	 * widget settings and let the shared shortcode renderer do the work.
	 *
	 * @return void
	 */
	protected function render() {
		$shortcode = ShortcodeComposer::shortcode_from_settings( (array) $this->get_settings_for_display() );

		// Through do_shortcode() on purpose, so a replaced [vakanssi_jobs] or a
		// do_shortcode_tag filter applies here too. The shortcode escapes its
		// own board; this outer pass is the only escape for whatever a replaced
		// shortcode or a do_shortcode_tag filter returns.
		echo wp_kses( Svg::strip_unsafe_elements( do_shortcode( $shortcode ) ), Svg::board() );
	}
}
