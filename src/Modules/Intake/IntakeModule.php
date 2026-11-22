<?php
/**
 * Application Intake module.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Intake;

use Vakanssi\Core\Container;
use Vakanssi\Core\Modules\AbstractModule;
use Vakanssi\Modules\Intake\Spam\AntispamSettingsPage;
use Vakanssi\Modules\Intake\Spam\SpamProviderResolver;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Application Intake feature: the native apply form, secure capture into
 * the candidate/application tables, and spam protection.
 *
 * Depends on Core and Jobs. Provides the apply path the Jobs module's eligibility
 * checker looks for, so jobs without an external URL become applyable.
 */
final class IntakeModule extends AbstractModule {

	/**
	 * {@inheritDoc}
	 */
	public function id() {
		return 'intake';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return __( 'Application Intake', 'vakanssi' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description() {
		return __( 'A built-in application form, secure CV handling, spam protection, and candidate capture.', 'vakanssi' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function dependencies() {
		return array( 'core', 'jobs' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function boot( Container $container ) {
		$spam    = new SpamGuard();
		$capture = new CaptureService();
		$form    = new ApplicationForm( $spam );

		$form->register();
		$challenge = new SpamProviderResolver();
		( new SubmissionHandler( $spam, $capture, $form, $challenge ) )->register();
		$challenge->register();
		( new AntispamSettingsPage() )->register();
		( new LinkedInLink() )->register();

		// DownloadEndpoint is deliberately NOT registered here. It streams CVs
		// this module captured, but reading a stored file is not intake: the
		// links to it are rendered by Applications, the candidate profile and
		// the REST API, none of which depend on `intake`. Registering it here
		// meant switching intake off (stop accepting new applications) silently
		// broke every existing CV link into a blank 200. It boots from
		// CoreModule instead, which is non-togglable. See CoreModule::boot().
	}
}
