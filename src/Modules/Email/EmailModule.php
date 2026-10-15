<?php
/**
 * Email & Notifications module.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Email;

use Vakanssi\Core\Container;
use Vakanssi\Core\Modules\AbstractModule;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The Email & Notifications feature: templated, logged, deduplicated emails
 * to applicants and the hiring team, driven by pipeline events, with editable
 * templates and sender settings.
 *
 * Listens for events rather than depending on the modules that emit them, so it
 * degrades gracefully when Intake or Pipeline are disabled.
 */
final class EmailModule extends AbstractModule {

	/**
	 * {@inheritDoc}
	 */
	public function id() {
		return 'email';
	}

	/**
	 * {@inheritDoc}
	 */
	public function label() {
		return __( 'Email & Notifications', 'vakanssi' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description() {
		return __( 'Automatic applicant confirmations, recruiter notifications, and rejection/offer emails with editable templates.', 'vakanssi' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function dependencies() {
		return array( 'core' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function boot( Container $container ) {
		$notifications = new Notifications();
		$notifications->register();

		// Exposed so the deferred-send queue can be flushed deterministically
		// (tests, WP-CLI contexts that skip the shutdown action).
		$container->singleton(
			'email.notifications',
			static function () use ( $notifications ) {
				return $notifications;
			}
		);

		( new EmailSettingsPage() )->register();
	}
}
