<?php
/**
 * Loopback HTTP requests to this site, with fallbacks for Docker and port-mapped setups.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Support;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Inside a container, siteurl may be localhost:8080 while the web server listens on
 * port 80, so the public URL refuses connections. Retry against 127.0.0.1 and the
 * "wordpress" service name with the original Host header.
 */
class Loopback {

	/**
	 * Addresses to try, in order.
	 *
	 * @param string $url Original URL.
	 * @return array<int, array{url: string, headers: array<string, string>}>
	 */
	public static function candidates( string $url ): array {
		$candidates = array(
			array(
				'url'     => $url,
				'headers' => array(),
			),
		);

		$parts = wp_parse_url( $url );
		if ( is_array( $parts ) && ! empty( $parts['host'] ) ) {
			$host = (string) $parts['host'];
			if ( ! empty( $parts['port'] ) ) {
				$host .= ':' . (int) $parts['port'];
			}
			$path = ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
			foreach ( array( 'http://127.0.0.1', 'http://wordpress' ) as $base ) {
				$candidates[] = array(
					'url'     => $base . $path,
					'headers' => array( 'Host' => $host ),
				);
			}
		}

		/**
		 * Filter the loopback addresses tried for a URL.
		 *
		 * Each item has url (string) and headers (array). The first item is the URL itself.
		 *
		 * @param array<int, array{url: string, headers: array<string, string>}> $candidates Candidates.
		 * @param string                                                           $url Original URL.
		 */
		$filtered = apply_filters( 'wp_ai_agent_loopback_candidates', $candidates, $url );
		if ( ! is_array( $filtered ) ) {
			return $candidates;
		}
		$out = array();
		foreach ( $filtered as $item ) {
			if ( is_array( $item ) && isset( $item['url'] ) && is_string( $item['url'] ) && '' !== $item['url'] ) {
				$out[] = array(
					'url'     => $item['url'],
					'headers' => isset( $item['headers'] ) && is_array( $item['headers'] ) ? $item['headers'] : array(),
				);
			}
		}
		return $out ? $out : $candidates;
	}

	/**
	 * GET the URL, falling back to the next candidate only when the connection fails.
	 *
	 * Headers in $args (for example X-WPAA-Bisect) are sent on every attempt.
	 *
	 * @param string               $url URL.
	 * @param array<string, mixed> $args wp_remote_get() arguments.
	 * @return array<string, mixed>|\WP_Error Response, or the last connection error.
	 */
	public static function get( string $url, array $args = array() ) {
		$base_headers = isset( $args['headers'] ) && is_array( $args['headers'] ) ? $args['headers'] : array();
		$last         = new \WP_Error( 'wpaa_loopback', __( 'The site could not be reached over loopback.', 'wp-ai-agent' ) );
		foreach ( self::candidates( $url ) as $candidate ) {
			$attempt            = $args;
			$attempt['headers'] = array_merge( $base_headers, $candidate['headers'] );
			$response           = wp_remote_get( $candidate['url'], $attempt );
			if ( ! is_wp_error( $response ) ) {
				return $response;
			}
			$last = $response;
		}
		return $last;
	}
}
