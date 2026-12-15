<?php
/**
 * Reference license server client.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Licensing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Talks to the REST API documented in README ("License server API").
 */
final class HttpLicenseClient implements LicenseClientInterface {

	/**
	 * Client for one license server.
	 *
	 * @param string $base Base URL without a trailing slash.
	 */
	public function __construct( private string $base ) {
	}

	/**
	 * {@inheritDoc}
	 */
	public function activate( string $key, array $site ): LicenseResult {
		return $this->license_call( '/licenses/activate', $key, $site );
	}

	/**
	 * {@inheritDoc}
	 */
	public function deactivate( string $key, array $site ): LicenseResult {
		return $this->license_call( '/licenses/deactivate', $key, $site );
	}

	/**
	 * {@inheritDoc}
	 */
	public function validate( string $key, array $site ): LicenseResult {
		return $this->license_call( '/licenses/validate', $key, $site );
	}

	/**
	 * {@inheritDoc}
	 */
	public function register_trial( array $site, int $local_start ): ?int {
		$response = $this->post( '/trials/register', $site + array( 'local_started_at' => $local_start ) );
		if ( null === $response['json'] || $response['code'] < 200 || $response['code'] >= 300 ) {
			return null;
		}
		$start = $response['json']['trial_started_at'] ?? null;
		if ( is_string( $start ) && ! ctype_digit( $start ) ) {
			$start = strtotime( $start );
		}
		return is_numeric( $start ) && (int) $start > 0 ? (int) $start : null;
	}

	/**
	 * Call a license endpoint. 5xx and non-JSON bodies count as network errors.
	 *
	 * @param string                $path Endpoint.
	 * @param string                $key License key.
	 * @param array<string, string> $site Site identity.
	 */
	private function license_call( string $path, string $key, array $site ): LicenseResult {
		$response = $this->post( $path, $site + array( 'license_key' => $key ) );
		if ( '' !== $response['error'] ) {
			return LicenseResult::network( $response['error'] );
		}
		if ( $response['code'] >= 500 || null === $response['json'] ) {
			/* translators: %d: HTTP status */
			return LicenseResult::network( sprintf( __( 'The license server returned HTTP %d.', 'wp-ai-agent' ), $response['code'] ) );
		}
		return LicenseResult::from_array( $response['json'] );
	}

	/**
	 * POST JSON.
	 *
	 * @param string               $path Endpoint.
	 * @param array<string, mixed> $body JSON body.
	 * @return array{code: int, json: array<string, mixed>|null, error: string}
	 */
	private function post( string $path, array $body ): array {
		$response = wp_remote_post(
			$this->base . $path,
			array(
				'timeout' => 15,
				'headers' => array(
					'Content-Type' => 'application/json',
					'Accept'       => 'application/json',
				),
				'body'    => (string) wp_json_encode( $body ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'code'  => 0,
				'json'  => null,
				'error' => $response->get_error_message(),
			);
		}
		$json = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		return array(
			'code'  => (int) wp_remote_retrieve_response_code( $response ),
			'json'  => is_array( $json ) ? $json : null,
			'error' => '',
		);
	}
}
