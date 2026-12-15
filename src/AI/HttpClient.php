<?php
/**
 * WordPress HTTP wrapper for provider calls.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\AI;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * POST/GET JSON without sending secrets to the debug log on purpose.
 */
class HttpClient {

	/**
	 * Perform an HTTP request and decode JSON when possible.
	 *
	 * @param string                $method HTTP method.
	 * @param string                $url URL.
	 * @param array<string, string> $headers Headers.
	 * @param string|null           $body Raw body.
	 * @return array{code: int, body: string, json: array<string, mixed>|null}
	 */
	public function request( string $method, string $url, array $headers, ?string $body = null, int $timeout = 60 ): array {
		$args = array(
			'method'  => $method,
			'headers' => $headers,
			'timeout' => $timeout,
		);
		if ( null !== $body ) {
			$args['body'] = $body;
		}

		/**
		 * Filters the HTTP arguments for an AI provider request.
		 *
		 * @param array<string, mixed> $args Request args.
		 * @param string               $url URL.
		 */
		$args = apply_filters( 'wp_ai_agent_http_args', $args, $url );

		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			throw new ProviderException( $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$raw  = (string) wp_remote_retrieve_body( $response );
		$json = json_decode( $raw, true );

		return array(
			'code' => $code,
			'body' => $raw,
			'json' => is_array( $json ) ? $json : null,
		);
	}

	/**
	 * POST a body and hand each received chunk to the callback.
	 * Falls back to a single buffered response when curl is missing.
	 *
	 * @param string                $url URL.
	 * @param array<string, string> $headers Headers.
	 * @param string                $body Body.
	 * @param callable              $on_chunk function(string $chunk): void.
	 */
	public function stream( string $url, array $headers, string $body, callable $on_chunk ): void {
		if ( ! function_exists( 'curl_init' ) ) {
			$response = $this->request( 'POST', $url, $headers, $body );
			$on_chunk( $response['body'] );
			if ( 200 !== $response['code'] ) {
				throw new ProviderException( __( 'The AI provider did not accept the streaming request.', 'wp-ai-agent' ) );
			}
			return;
		}

		$header_lines = array();
		foreach ( $headers as $name => $value ) {
			$header_lines[] = $name . ': ' . $value;
		}
		$handle = curl_init( $url );
		if ( false === $handle ) {
			throw new ProviderException( __( 'Could not start the streaming request.', 'wp-ai-agent' ) );
		}
		curl_setopt_array(
			$handle,
			array(
				CURLOPT_POST           => true,
				CURLOPT_POSTFIELDS     => $body,
				CURLOPT_HTTPHEADER     => $header_lines,
				CURLOPT_RETURNTRANSFER => false,
				CURLOPT_TIMEOUT        => 60,
				CURLOPT_WRITEFUNCTION  => static function ( $curl, string $data ) use ( $on_chunk ): int {
					unset( $curl );
					$on_chunk( $data );
					return strlen( $data );
				},
			)
		);
		$ok   = curl_exec( $handle );
		$code = (int) curl_getinfo( $handle, CURLINFO_RESPONSE_CODE );
		curl_close( $handle );
		if ( false === $ok || ( $code && ( $code < 200 || $code >= 300 ) ) ) {
			throw new ProviderException( __( 'The AI provider did not accept the streaming request.', 'wp-ai-agent' ) );
		}
	}
}
