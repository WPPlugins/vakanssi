<?php
/**
 * Shared HTTP helper for CAPTCHA "siteverify"-style endpoints.
 *
 * @package Vakanssi
 */

namespace Vakanssi\Modules\Intake\Spam;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * POSTs a challenge token to a provider's siteverify endpoint and decodes the
 * JSON response. Every challenge provider shares this one HTTP call shape, so
 * the transport/error handling only lives in one place.
 */
final class Siteverify {

	/**
	 * POST to a provider's siteverify endpoint.
	 *
	 * @param string $url      Verify endpoint.
	 * @param string $secret   Provider secret key.
	 * @param string $token    Client response token.
	 * @param string $remoteip Optional client IP.
	 * @return array|\WP_Error Decoded JSON array on success; WP_Error on transport/parse failure.
	 */
	public static function post( $url, $secret, $token, $remoteip = '' ) {
		$body = array(
			'secret'   => $secret,
			'response' => $token,
		);

		if ( '' !== $remoteip ) {
			$body['remoteip'] = $remoteip;
		}

		$response = wp_remote_post(
			$url,
			array(
				'timeout' => 5,
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $decoded ) ) {
			return new \WP_Error( 'vakanssi_siteverify_bad', __( 'Unexpected response from the anti-spam verification service.', 'vakanssi' ) );
		}

		return $decoded;
	}
}
