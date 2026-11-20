<?php
/**
 * A stage move with the mover's email choice applied.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Pipeline;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Moves an application to a stage the way a person choosing in the move
 * modal does: their email choice wins over the stage template's
 * automatic-send flag for this one transition.
 *
 * {@see PipelineService::move()} on its own sends the stage email whenever
 * the template's automatic-send flag says so. A caller that offers the
 * choice ("Send email & move" / "Move without emailing") goes through here
 * instead, so the choice is applied the same way everywhere.
 *
 * It checks no capability: the caller authorizes first.
 */
final class StageMove {

	/**
	 * Move the application, applying the email choice for this move only.
	 *
	 * @param int       $application_id         Application id.
	 * @param int       $stage_id               Destination stage id.
	 * @param int|null  $expected_from_stage_id The stage the caller last saw it in, or null for no precondition.
	 * @param bool|null $notify                 true sends the stage email even when the template's automatic
	 *                                          send is off, false sends none, null lets the template decide.
	 * @return true|\WP_Error What {@see PipelineService::move()} returns.
	 */
	public static function run( $application_id, $stage_id, $expected_from_stage_id, $notify ) {
		$suppress = false === $notify;
		$force    = true === $notify;

		if ( $suppress ) {
			add_filter( 'vakanssi/email/stage_notification', '__return_false', 100 );
		}
		if ( $force ) {
			// "Send email & move": the user chose to email, so the template's
			// automatic-send flag is bypassed for this one transition.
			add_filter( 'vakanssi/email/force_stage_notification', '__return_true', 100 );
		}
		try {
			return ( new PipelineService() )->move( $application_id, $stage_id, $expected_from_stage_id );
		} finally {
			if ( $suppress ) {
				remove_filter( 'vakanssi/email/stage_notification', '__return_false', 100 );
			}
			if ( $force ) {
				remove_filter( 'vakanssi/email/force_stage_notification', '__return_true', 100 );
			}
		}
	}
}
