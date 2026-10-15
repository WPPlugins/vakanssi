<?php
/**
 * Resolves which job a page-builder widget should render for.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Jobs\Builders;

use Vakanssi\Modules\Jobs\JobPostType;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Small, builder-free helper so it stays testable without Elementor/Divi
 * installed (the Widget_Base / ET_Builder_Module shells cannot be). Mirrors the
 * job resolution the `[vakanssi_job_apply]` / `[vakanssi_job_details]`
 * shortcodes already use: an explicit job id wins; otherwise the current
 * single-job page's queried object; otherwise nothing.
 */
final class WidgetContext {

	/**
	 * Resolve the target job id for a builder widget.
	 *
	 * An explicit id is honoured only when it actually points at a job, so a
	 * stray id typed into the widget (or one left over after a post was
	 * deleted/changed) can never make the widget render for the wrong post type.
	 *
	 * @param int $explicit_id A job id set on the widget (0 = use the current job).
	 * @return int A `vakanssi_job` post id, or 0 when none resolves.
	 */
	public static function resolve_job_id( $explicit_id ) {
		$explicit_id = absint( $explicit_id );
		if ( $explicit_id > 0 ) {
			return JobPostType::POST_TYPE === get_post_type( $explicit_id ) ? $explicit_id : 0;
		}

		if ( is_singular( JobPostType::POST_TYPE ) ) {
			return (int) get_queried_object_id();
		}

		return 0;
	}

	/**
	 * Whether Elementor is currently rendering inside its editor canvas.
	 * Guarded so it is safe to call anywhere — returns false when Elementor is
	 * absent (e.g. under the test suite) instead of fataling.
	 *
	 * @return bool
	 */
	public static function is_elementor_edit_mode() {
		return class_exists( '\Elementor\Plugin' )
			&& isset( \Elementor\Plugin::$instance->editor )
			&& \Elementor\Plugin::$instance->editor->is_edit_mode();
	}

	/**
	 * Echo an editor-only placeholder: a muted dashed box explaining what the
	 * widget will show on the live page. Front-end visitors never see it (the
	 * callers only render it in edit mode), so a small inline style is fine and
	 * keeps it out of the front-end stylesheet.
	 *
	 * @param string $message Already-translated, plain-text message.
	 * @return void
	 */
	public static function render_placeholder( $message ) {
		printf(
			'<div class="vakanssi-elementor-placeholder" style="padding:1.25em;border:1px dashed currentColor;border-radius:4px;opacity:.55;text-align:center;font-size:.9em;">%s</div>',
			esc_html( $message )
		);
	}
}
