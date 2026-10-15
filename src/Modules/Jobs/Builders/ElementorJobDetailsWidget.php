<?php
/**
 * Elementor "Vakanssi Job Details" widget.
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
 * A thin Elementor shell over the `[vakanssi_job_details]` shortcode: drops the
 * job facts block (location, workplace, employment, salary, closing date) onto
 * a Theme Builder Single template or any page. render() routes through the
 * shortcode (a pure passthrough to {@see \Vakanssi\Modules\Jobs\JobDetails::details_html()}),
 * so the output — and its Google-for-Jobs-consistent field visibility — is
 * identical, with no markup duplicated. The block is pure display, so it
 * previews live in the editor whenever a job resolves.
 */
class ElementorJobDetailsWidget extends \Elementor\Widget_Base {

	/**
	 * Widget slug.
	 *
	 * @return string
	 */
	public function get_name() {
		return 'vakanssi-job-details';
	}

	/**
	 * Widget title shown in the Elementor panel.
	 *
	 * @return string
	 */
	public function get_title() {
		return __( 'Vakanssi Job Details', 'vakanssi' );
	}

	/**
	 * Panel icon.
	 *
	 * @return string
	 */
	public function get_icon() {
		return 'eicon-info-circle-o';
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
		return array( 'job', 'details', 'salary', 'location', 'facts', 'vakanssi' );
	}

	/**
	 * Stylesheet Elementor must load whenever this widget is on the page — the
	 * editor preview as well as the live page. Enqueuing inside render() alone
	 * never reaches Elementor's editor iframe, which is why the details block
	 * showed as unstyled text in the editor. Declaring it here loads it in both.
	 *
	 * @return string[]
	 */
	public function get_style_depends() {
		return array( 'vakanssi-careers' );
	}

	/**
	 * Controls.
	 *
	 * @return void
	 */
	protected function register_controls() {
		$this->start_controls_section(
			'section_details',
			array(
				'label' => __( 'Job Details', 'vakanssi' ),
				'tab'   => Controls_Manager::TAB_CONTENT,
			)
		);

		$this->add_control(
			'job_id',
			array(
				'label'       => __( 'Job', 'vakanssi' ),
				'type'        => Controls_Manager::NUMBER,
				'default'     => 0,
				'min'         => 0,
				'description' => __( 'Leave 0 to use the current job (on a single-job template). Enter a specific job ID to show that job\'s details on any page.', 'vakanssi' ),
			)
		);

		$this->end_controls_section();
	}

	/**
	 * Front-end (and live editor preview) output. When no job resolves — a
	 * normal page, or the editor with no preview job set — the front end prints
	 * nothing and the editor shows a placeholder.
	 *
	 * @return void
	 */
	protected function render() {
		$settings = $this->get_settings_for_display();
		$job_id   = WidgetContext::resolve_job_id( isset( $settings['job_id'] ) ? $settings['job_id'] : 0 );

		if ( ! $job_id ) {
			if ( WidgetContext::is_elementor_edit_mode() ) {
				WidgetContext::render_placeholder(
					__( 'The job details appear here on a single-job template, or set a specific Job ID above.', 'vakanssi' )
				);
			}
			return;
		}

		// Routed through the shortcode rather than calling details_html()
		// directly: [vakanssi_job_details] adds only an absint() and a
		// singular-post fallback, both already satisfied here, and a replaced
		// shortcode or a do_shortcode_tag filter keeps applying. The shortcode
		// escapes its own block; this outer pass is the only escape for
		// whatever a replaced shortcode or a do_shortcode_tag filter returns.
		echo wp_kses( Svg::strip_unsafe_elements( do_shortcode( sprintf( '[vakanssi_job_details id="%d"]', (int) $job_id ) ) ), Svg::rich() );
	}
}
