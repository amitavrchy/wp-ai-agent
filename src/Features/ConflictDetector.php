<?php
/**
 * Attribute fatals to plugins and bisect them for one request only.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Features;

use CodeSaucer\WpAiAgent\Debug\DebugCenter;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Finds plugins named by errors. A bisect disables plugins only on the loopback request.
 */
class ConflictDetector {

	/**
	 * Group recent errors by the plugin file that owns them.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function report(): array {
		$snapshot = ( new DebugCenter() )->snapshot();
		$groups   = array();
		foreach ( $snapshot['errors'] ?? array() as $error ) {
			if ( ! is_array( $error ) ) {
				continue;
			}
			$plugin = $this->plugin_from_path( (string) ( $error['file'] ?? '' ) );
			$key    = $plugin ?? 'unknown';
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = array(
					'plugin' => $plugin,
					'count'  => 0,
					'sample' => (string) ( $error['message'] ?? '' ),
				);
			}
			++$groups[ $key ]['count'];
		}

		$log = (string) ( $snapshot['log_tail'] ?? '' );
		if ( preg_match_all( '/in\s+(\S*wp-content\/plugins\/\S+)\s+on line/', $log, $m ) ) {
			foreach ( $m[1] as $path ) {
				$plugin = $this->plugin_from_path( $path );
				if ( null === $plugin ) {
					continue;
				}
				if ( ! isset( $groups[ $plugin ] ) ) {
					$groups[ $plugin ] = array(
						'plugin' => $plugin,
						'count'  => 0,
						'sample' => __( 'Mentioned in debug.log.', 'wp-ai-agent' ),
					);
				}
				++$groups[ $plugin ]['count'];
			}
		}

		return array_values( $groups );
	}

	/**
	 * Request the front page with some plugins disabled for that request only.
	 *
	 * @param array<int, string> $disable Plugin basenames to skip on the loopback.
	 * @return array<string, mixed>
	 */
	public function probe( array $disable ): array {
		$disable = array_values( array_filter( array_map( 'strval', $disable ) ) );
		$header  = self::header_for( $disable );
		// Loopback fallbacks for Docker/port-mapped sites; the signed header goes on every attempt.
		$response = \CodeSaucer\WpAiAgent\Support\Loopback::get(
			home_url( '/' ),
			array(
				'timeout'     => 20,
				'redirection' => 0,
				'sslverify'   => false,
				'headers'     => array(
					'X-WPAA-Bisect' => $header,
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'ok'       => false,
				'disabled' => $disable,
				'detail'   => $response->get_error_message(),
			);
		}
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );
		$fatal = $code >= 500 || str_contains( $body, 'critical error' ) || str_contains( $body, 'Fatal error' );
		return array(
			'ok'       => ! $fatal && $code > 0,
			'code'     => $code,
			'disabled' => $disable,
			'detail'   => $fatal ? __( 'The front page still failed with those plugins skipped for this request only.', 'wp-ai-agent' ) : __( 'The front page responded while those plugins were skipped for this request only. Nothing was deactivated.', 'wp-ai-agent' ),
		);
	}

	/**
	 * Signed header the mu-plugin will trust.
	 *
	 * @param array<int, string> $disable Plugin basenames.
	 */
	public static function header_for( array $disable ): string {
		$list = implode( ',', $disable );
		return $list . '|' . hash_hmac( 'sha256', $list, wp_salt( 'auth' ) );
	}

	/**
	 * Plugin basename from an absolute path, or null.
	 *
	 * @param string $path File path.
	 */
	public function plugin_from_path( string $path ): ?string {
		$norm = wp_normalize_path( $path );
		$root = wp_normalize_path( WP_PLUGIN_DIR );
		if ( ! str_starts_with( $norm, $root . '/' ) ) {
			return null;
		}
		$rest = substr( $norm, strlen( $root ) + 1 );
		$top  = strtok( $rest, '/' );
		if ( ! is_string( $top ) || '' === $top ) {
			return null;
		}
		if ( str_ends_with( $top, '.php' ) ) {
			return $top;
		}
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( array_keys( get_plugins() ) as $file ) {
			if ( str_starts_with( $file, $top . '/' ) ) {
				return $file;
			}
		}
		return $top . '/' . $top . '.php';
	}
}
