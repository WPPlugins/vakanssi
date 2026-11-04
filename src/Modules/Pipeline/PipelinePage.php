<?php
/**
 * Pipeline Kanban admin page.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Pipeline;

use Vakanssi\Modules\Email\EmailTemplates;
use Vakanssi\Modules\Email\Mailer;
use Vakanssi\Support\Iso;
use Vakanssi\Security\Capabilities;
use Vakanssi\Security\ProtectedStorage;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The "Pipeline" screen: mounts the build-free React Kanban island and provides
 * it the REST root, a REST nonce, the job list, and the current user's move
 * capability. The island talks to the `vakanssi/v1` applications/stages/move routes.
 */
class PipelinePage {

	const SLUG = 'vakanssi-pipeline';

	/**
	 * Hook registration.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Enqueue the island + dependencies on the Pipeline screen only.
	 *
	 * @param string $hook Current admin page hook.
	 * @return void
	 */
	public function enqueue( $hook ) {
		if ( false === strpos( (string) $hook, InboxPage::SLUG ) ) {
			return;
		}

		// Loads on both the Board and List views: the List view's drawer host
		// (assets/js/pipeline.js's ListDrawerHost) needs the same island, REST
		// settings, and stylesheet the Board uses, so the candidate drawer can
		// open over either screen.
		wp_enqueue_script(
			'vakanssi-pipeline',
			VAKANSSI_PLUGIN_URL . 'assets/js/pipeline.js',
			array( 'wp-element', 'wp-api-fetch', 'wp-components', 'wp-i18n', 'wp-hooks', 'vakanssi-api', 'vakanssi-ui' ),
			$this->asset_version( 'assets/js/pipeline.js' ),
			true
		);

		wp_enqueue_style( 'wp-components' );
		wp_enqueue_style( 'vakanssi-ui' );
		wp_enqueue_style( 'vakanssi-pipeline', VAKANSSI_PLUGIN_URL . 'assets/css/pipeline.css', array( 'wp-components' ), $this->asset_version( 'assets/css/pipeline.css' ) );

		if ( function_exists( 'wp_set_script_translations' ) ) {
			wp_set_script_translations( 'vakanssi-pipeline', 'vakanssi', VAKANSSI_PLUGIN_DIR . 'languages' );
		}

		wp_localize_script(
			'vakanssi-pipeline',
			'vakanssiPipeline',
			array(
				// REST root + nonce now live on the shared `vakanssi-api` client.
				'currentUser'    => get_current_user_id(),
				'canMove'        => current_user_can( Capabilities::MOVE_APPLICATION ),
				'canEdit'        => current_user_can( Capabilities::EDIT_APPLICATION ),
				// Whether the drawer's 0-4 stars are interactive. Mirrors the
				// capability behind POST /applications/{id}/rating
				// (EVALUATE_APPLICATION, see ApplicationsController): a Hiring
				// Manager can evaluate but not edit, so deciding this from
				// `canEdit` showed that role read-only stars for a write the
				// route would accept.
				'canRate'        => current_user_can( Capabilities::EVALUATE_APPLICATION ),
				'canDelete'      => current_user_can( Capabilities::DELETE_APPLICATION ),
				'jobs'           => $this->jobs(),
				// Accept hint for the drawer's CV upload control (file dialog
				// filter only; ProtectedStorage stays authoritative server-side).
				'cvAccept'       => '.' . implode( ',.', ProtectedStorage::enabled_cv_extensions() ),
				'cvMaxMb'        => max( 1, (int) round( ( new ProtectedStorage() )->max_upload_size() / MB_IN_BYTES ) ),
				'rejectEnabled'  => ( new EmailTemplates() )->is_enabled( 'reject' ),
				'offerEnabled'   => ( new EmailTemplates() )->is_enabled( 'offer' ),
				// Whether this site can send at all. The two flags above answer
				// "is that template switched on", which is a different question:
				// with the Email module off every send is refused whatever the
				// per-template flags say, and the drawer went on offering the
				// ad-hoc composer for it.
				'canEmail'       => Mailer::sending_enabled(),
				// Base URL for the drawer's "See all N applications" cross-link
				// (the list, filtered to one candidate).
				'candidatesUrl'  => esc_url_raw( admin_url( 'admin.php?page=' . InboxPage::SLUG ) ),
				// Drawer contact-detail editing: country-picker options + whether the
				// LinkedIn field is offered (mirrors the intake `enable_linkedin` setting).
				'countries'      => Iso::countries(),
				'enableLinkedin' => (bool) vakanssi_setting( 'enable_linkedin', true ),
				// The site's UTC offset now, in seconds, so a card can tell
				// which calendar day it is on the site (its own day arrives as
				// `created_day`); the browser's zone can be a day off.
				'siteUtcOffset'  => (int) wp_timezone()->getOffset( new \DateTimeImmutable( 'now' ) ),
			)
		);

		wp_enqueue_script(
			'vakanssi-rest-canary',
			VAKANSSI_PLUGIN_URL . 'assets/js/rest-canary.js',
			array(),
			$this->asset_version( 'assets/js/rest-canary.js' ),
			true
		);
		wp_localize_script(
			'vakanssi-rest-canary',
			'vakanssiRestCanary',
			array(
				// A route every viewer of this screen can read: the screen and
				// GET /stages both need VIEW_APPLICATIONS, and the board asks it
				// anyway. It used to be /health, which needs MANAGE_SETTINGS, so
				// every Recruiter and Hiring Manager logged a 403 on every load
				// (docs audit #57). Any vakanssi/v1 route answers the question
				// the canary asks: is this namespace reachable at all.
				'probeUrl' => esc_url_raw( rest_url( 'vakanssi/v1/stages' ) ),
				'nonce'    => wp_create_nonce( 'wp_rest' ),
				'title'    => __( 'Vakanssi can’t reach the WordPress REST API.', 'vakanssi' ),
				'message'  => __( 'A security plugin or firewall is blocking it, so the boards on this screen will not load. Allow the “vakanssi/v1” REST namespace in your security plugin.', 'vakanssi' ),
				'linkText' => __( 'See the compatibility guide', 'vakanssi' ),
				'docsUrl'  => vakanssi_docs_url( 'security/server-compatibility' ),
			)
		);
	}

	/**
	 * Cache-busting version for a bundled asset: its file mtime when available,
	 * falling back to the plugin version. Ensures build-free source changes reach
	 * the browser without a plugin-version bump.
	 *
	 * @param string $relative Path relative to the plugin dir.
	 * @return string
	 */
	private function asset_version( $relative ) {
		$file = VAKANSSI_PLUGIN_DIR . $relative;

		return file_exists( $file ) ? (string) filemtime( $file ) : VAKANSSI_VERSION;
	}

	/**
	 * Published jobs for the board's job selector. Delegates to JobOptions so
	 * two jobs sharing a title get an unambiguous `label` (location, or id).
	 *
	 * @return array<int, array{id: int, title: string, label: string}>
	 */
	private function jobs() {
		return JobOptions::for_selector();
	}
}
