<?php
/**
 * Loopback health check after a change is applied.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Changes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Requests the front end and wp-admin. A fatal response fails the check.
 */
class HealthCheck {

	/**
	 * Run both checks.
	 *
	 * @param int $change_set_id Change set id, for filters.
	 * @return array<string, mixed>
	 */
	public function run( int $change_set_id = 0, array $operations = array() ): array {
		/**
		 * Short-circuit the live health check.
		 *
		 * Return an array with ok (bool) and checks to skip HTTP. Production
		 * does not use this. Extensions can add checks via wp_ai_agent_health_checks.
		 *
		 * @param mixed $pre Existing short-circuit value.
		 * @param int   $change_set_id Change set id.
		 */
		$pre = apply_filters( 'wp_ai_agent_pre_health_check', null, $change_set_id );
		if ( is_array( $pre ) && array_key_exists( 'ok', $pre ) ) {
			return $pre;
		}

		$checks = array();
		foreach ( $this->targets( $operations ) as $label => $target ) {
			$checks[ $label ] = $this->request( $target['url'], ! empty( $target['auth'] ) );
		}

		/**
		 * Extra health checks from future scanners (speed, security).
		 *
		 * Each item is an array with ok (bool) and detail (string).
		 *
		 * @param array<string, array<string, mixed>> $checks Checks so far.
		 * @param int                                 $change_set_id Change set id.
		 */
		$checks = apply_filters( 'wp_ai_agent_health_checks', $checks, $change_set_id );

		$ok = true;
		foreach ( $checks as $check ) {
			if ( is_array( $check ) && empty( $check['ok'] ) ) {
				$ok = false;
			}
		}

		return array(
			'ok'     => $ok,
			'checks' => $checks,
		);
	}

	/**
	 * URLs that should still respond after a change.
	 *
	 * @param array<int, array<string, mixed>> $operations Applied operations.
	 * @return array<string, array{url: string, auth: bool}>
	 */
	public function targets( array $operations = array() ): array {
		$urls = array(
			'frontend' => array(
				'url'  => home_url( '/' ),
				'auth' => false,
			),
			'admin'    => array(
				'url'  => admin_url( 'index.php' ),
				'auth' => true,
			),
		);

		if ( function_exists( 'wc_get_page_permalink' ) ) {
			foreach ( array( 'shop', 'cart', 'checkout' ) as $page ) {
				$link = wc_get_page_permalink( $page );
				if ( is_string( $link ) && '' !== $link ) {
					$urls[ 'woo_' . $page ] = array(
						'url'  => $link,
						'auth' => false,
					);
				}
			}
		}

		foreach ( \CodeSaucer\WpAiAgent\Settings\Settings::health_paths() as $index => $path ) {
			// Relative paths are on this site. Absolute URLs were limited to this site's host when saved.
			$urls[ 'extra_' . $index ] = array(
				'url'  => str_starts_with( $path, '/' ) ? home_url( $path ) : $path,
				'auth' => false,
			);
		}

		foreach ( $operations as $op ) {
			$post_id = (int) ( $op['post_id'] ?? 0 );
			if ( $post_id && 'publish' === get_post_status( $post_id ) ) {
				$link = get_permalink( $post_id );
				if ( is_string( $link ) && '' !== $link ) {
					$urls[ 'post_' . $post_id ] = array(
						'url'  => $link,
						'auth' => false,
					);
				}
			}
		}

		return $urls;
	}

	/**
	 * One loopback request.
	 *
	 * @param string $url URL.
	 * @param bool   $authenticated Whether to send an admin cookie.
	 * @return array<string, mixed>
	 */
	private function request( string $url, bool $authenticated ): array {
		$args = array(
			'timeout'     => 20,
			'redirection' => 0,
			'sslverify'   => false,
			'headers'     => array(),
			'cookies'     => $authenticated ? $this->auth_cookies() : array(),
		);

		$response = \CodeSaucer\WpAiAgent\Support\Loopback::get( $url, $args );
		if ( is_wp_error( $response ) ) {
			return array(
				'ok'            => false,
				'connect_error' => true,
				'detail'        => $response->get_error_message(),
				'code'          => 0,
			);
		}

		$code  = (int) wp_remote_retrieve_response_code( $response );
		$body  = (string) wp_remote_retrieve_body( $response );
		$fatal = $code >= 500
			|| str_contains( $body, 'There has been a critical error' )
			|| str_contains( $body, 'Fatal error' )
			|| str_contains( $body, 'Parse error' );

		return array(
			'ok'            => ! $fatal && $code > 0,
			'connect_error' => false,
			'code'          => $code,
			'detail'        => $fatal ? __( 'The response looks like a PHP fatal error.', 'wp-ai-agent' ) : '',
		);
	}

	/**
	 * Short-lived auth cookies so wp-admin is actually loaded.
	 *
	 * @return array<int, \WP_Http_Cookie>
	 */
	private function auth_cookies(): array {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			$admins = get_users(
				array(
					'role'   => 'administrator',
					'number' => 1,
					'fields' => array( 'ID' ),
				)
			);
			if ( $admins ) {
				$user_id = (int) $admins[0]->ID;
			}
		}
		if ( ! $user_id ) {
			return array();
		}

		$expiration = time() + 120;
		$cookies    = array();
		$auth_name  = is_ssl() ? SECURE_AUTH_COOKIE : AUTH_COOKIE;
		$auth_value = wp_generate_auth_cookie( $user_id, $expiration, is_ssl() ? 'secure_auth' : 'auth' );
		$cookies[]  = new \WP_Http_Cookie(
			array(
				'name'  => $auth_name,
				'value' => $auth_value,
				'path'  => ADMIN_COOKIE_PATH,
			)
		);
		$cookies[]  = new \WP_Http_Cookie(
			array(
				'name'  => LOGGED_IN_COOKIE,
				'value' => wp_generate_auth_cookie( $user_id, $expiration, 'logged_in' ),
				'path'  => COOKIEPATH,
			)
		);
		return $cookies;
	}
}
