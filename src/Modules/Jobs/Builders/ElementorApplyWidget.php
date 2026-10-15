<?php
/**
 * Elementor "Vakanssi Application Form" widget.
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
use Vakanssi\Modules\Jobs\JobDetails;
use Vakanssi\Modules\Jobs\JobFields;
use Vakanssi\Support\Svg;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A thin Elementor shell over {@see JobDetails::apply_html()}: drops a job's
 * application call-to-action — the built-in intake form, an external apply
 * button, or the "closed" notice, whichever the job is set up for — onto a
 * Theme Builder Single template or any page. render() delegates to the same
 * renderer the `[vakanssi_job_apply]` shortcode uses, so the output is
 * identical, and no application markup is duplicated.
 */
class ElementorApplyWidget extends \Elementor\Widget_Base {

	/**
	 * Widget slug.
	 *
	 * @return string
	 */
	public function get_name() {
		return 'vakanssi-job-apply';
	}

	/**
	 * Widget title shown in the Elementor panel.
	 *
	 * @return string
	 */
	public function get_title() {
		return __( 'Vakanssi Application Form', 'vakanssi' );
	}

	/**
	 * Panel icon.
	 *
	 * @return string
	 */
	public function get_icon() {
		return 'eicon-form-horizontal';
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
		return array( 'apply', 'application', 'form', 'job', 'hiring', 'vakanssi' );
	}

	/**
	 * Stylesheet Elementor must load whenever this widget is on the page — the
	 * editor preview as well as the live page. Enqueuing inside render() alone
	 * never reaches Elementor's editor iframe, which is why the form showed
	 * unstyled in the editor. Declaring it here loads it in both contexts.
	 *
	 * @return string[]
	 */
	public function get_style_depends() {
		return array( 'vakanssi-careers' );
	}

	/**
	 * Script Elementor must load in both the editor preview and the live page
	 * (the intake form's progressive enhancement).
	 *
	 * @return string[]
	 */
	public function get_script_depends() {
		return array( 'vakanssi-careers' );
	}

	/**
	 * Controls.
	 *
	 * @return void
	 */
	protected function register_controls() {
		$this->start_controls_section(
			'section_apply',
			array(
				'label' => __( 'Application Form', 'vakanssi' ),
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
				'description' => __( 'Leave 0 to use the current job (on a single-job template). Enter a specific job ID to show that job\'s form on any page.', 'vakanssi' ),
			)
		);

		$this->end_controls_section();
	}

	/**
	 * Front-end (and live editor preview) output. When a job resolves the real
	 * apply block renders in both the editor and the front end — the intake
	 * form's anti-spam token is stateless (nothing is stored at render time), so
	 * previewing it in the editor is side-effect-free and gives a true WYSIWYG.
	 * When no job resolves — a normal page with no ID, or the editor with no
	 * preview job — the front end prints nothing and the editor shows a
	 * placeholder.
	 *
	 * @return void
	 */
	protected function render() {
		$settings = $this->get_settings_for_display();
		$job_id   = WidgetContext::resolve_job_id( isset( $settings['job_id'] ) ? $settings['job_id'] : 0 );

		if ( ! $job_id ) {
			if ( WidgetContext::is_elementor_edit_mode() ) {
				WidgetContext::render_placeholder(
					__( 'The application form appears here on a single-job template, or set a specific Job ID above.', 'vakanssi' )
				);
			}
			return;
		}

		// Deliberately NOT routed through [vakanssi_job_apply]:
		// Shortcodes::render_apply() adds a post_type and a 'publish' ===
		// post_status guard that apply_html() does not, so the shortcode
		// route would render nothing for a draft job here, which is exactly
		// when someone is building this template in the Elementor editor.
		echo wp_kses( Svg::strip_unsafe_elements( ( new JobDetails( new JobFields() ) )->apply_html( $job_id ) ), Svg::apply_form() );
	}
}
