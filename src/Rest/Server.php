<?php
/**
 * REST route server.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Rest;

use Vakanssi\Core\Container;
use Vakanssi\Rest\Routes\HealthController;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the plugin's REST controllers on `rest_api_init`.
 *
 * Core controllers are registered directly; feature modules attach their own via
 * the `vakanssi/rest/register_routes` action, receiving this server so they can pull
 * the container.
 */
class Server {

	/**
	 * Service container.
	 *
	 * @var Container
	 */
	private $container;

	/**
	 * Constructor.
	 *
	 * @param Container $container Service container.
	 */
	public function __construct( Container $container ) {
		$this->container = $container;
	}

	/**
	 * Register all routes.
	 *
	 * @return void
	 */
	public function register_routes() {
		( new HealthController( $this->container ) )->register();

		/**
		 * Fires so modules can register their own REST controllers.
		 *
		 * @param Server    $server    This server instance.
		 * @param Container $container The service container.
		 */
		do_action( 'vakanssi/rest/register_routes', $this, $this->container );
	}

	/**
	 * Expose the container to modules registering routes on the action above.
	 *
	 * @return Container
	 */
	public function container() {
		return $this->container;
	}
}
