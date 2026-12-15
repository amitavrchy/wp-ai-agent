<?php
/**
 * Plugin Name: WP AI Agent Fatal Guard
 * Description: Rolls back the last WP AI Agent change if that change white-screens the site. Installed by WP AI Agent. Do not edit.
 * Version: 0.1.0
 * Author: WP AI Agent
 *
 * @package WP_AI_Agent
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_AI_AGENT_GUARD_WINDOW' ) ) {
	// Seconds after a successful change during which a fatal still rolls it back.
	define( 'WP_AI_AGENT_GUARD_WINDOW', 180 );
}

if ( ! function_exists( 'wp_ai_agent_guard_invalidate' ) ) {
	/**
	 * Drop cached bytecode for one file in this process's opcache.
	 *
	 * @param string $file Absolute path.
	 */
	function wp_ai_agent_guard_invalidate( $file ) {
		$file = (string) $file;
		if ( '' === $file || ! str_ends_with( strtolower( $file ), '.php' ) ) {
			return;
		}
		if ( function_exists( 'opcache_invalidate' ) ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- opcache.restrict_api can make this warn.
			@opcache_invalidate( $file, true );
		}
	}
}

/**
 * The approval may run in another PHP process (wp-cli, cron) whose opcache is not
 * this web server's. Before any regular plugin loads, drop this server's cached
 * bytecode for files the current change touches, so the loopback health check and
 * the next visitors run the code that is really on disk.
 */
( static function () {
	if ( ! function_exists( 'opcache_invalidate' ) ) {
		return;
	}
	$dir   = WP_CONTENT_DIR . '/wp-ai-agent-data';
	$state = $dir . '/active-changeset.json';
	if ( is_readable( $state ) ) {
		$data = json_decode( (string) file_get_contents( $state ), true );
		if ( is_array( $data ) ) {
			$phase = (string) ( $data['phase'] ?? 'applying' );
			$age   = time() - (int) ( $data['applied_at'] ?? 0 );
			if ( 'applying' === $phase || ( 'applied' === $phase && $age >= 0 && $age < WP_AI_AGENT_GUARD_WINDOW ) ) {
				foreach ( (array) ( $data['files'] ?? array() ) as $file ) {
					wp_ai_agent_guard_invalidate( $file );
				}
			}
		}
	}

	// Files written, restored, or deleted in the last minute (including rollbacks).
	$pending = $dir . '/opcache-pending.json';
	if ( is_readable( $pending ) ) {
		$list = json_decode( (string) file_get_contents( $pending ), true );
		if ( is_array( $list ) ) {
			$now = time();
			foreach ( $list as $file => $written ) {
				if ( is_string( $file ) && is_int( $written ) && $now - $written < 60 ) {
					wp_ai_agent_guard_invalidate( $file );
				}
			}
		}
	}
} )();

/**
 * Disable plugins for this request only when the header is signed with the site salt.
 * Used by the conflict bisect. It never writes the active_plugins option.
 */
add_filter(
	'option_active_plugins',
	static function ( $plugins ) {
		if ( ! is_array( $plugins ) ) {
			return $plugins;
		}
		$header = isset( $_SERVER['HTTP_X_WPAA_BISECT'] ) ? (string) $_SERVER['HTTP_X_WPAA_BISECT'] : '';
		$parts  = explode( '|', $header, 2 );
		if ( 2 !== count( $parts ) || ! function_exists( 'wp_salt' ) ) {
			return $plugins;
		}
		$expect = hash_hmac( 'sha256', $parts[0], wp_salt( 'auth' ) );
		if ( ! hash_equals( $expect, $parts[1] ) ) {
			return $plugins;
		}
		$disable = array_filter( explode( ',', $parts[0] ) );
		return array_values( array_diff( $plugins, $disable ) );
	}
);

/**
 * Standalone on purpose: this file must run even when the main plugin cannot.
 */
register_shutdown_function(
	static function () {
		$error = error_get_last();
		$fatal = array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR );
		if ( ! is_array( $error ) || ! in_array( $error['type'], $fatal, true ) ) {
			return;
		}

		$dir   = WP_CONTENT_DIR . '/wp-ai-agent-data';
		$state = $dir . '/active-changeset.json';
		if ( ! is_readable( $state ) ) {
			return;
		}

		$data = json_decode( (string) file_get_contents( $state ), true );
		if ( ! is_array( $data ) || empty( $data['snapshot'] ) ) {
			return;
		}
		$age = time() - (int) ( $data['applied_at'] ?? 0 );
		if ( 'applied' === ( $data['phase'] ?? 'applying' ) && ( $age < 0 || $age >= WP_AI_AGENT_GUARD_WINDOW ) ) {
			// The change passed its health check and the guard window has closed.
			return;
		}

		$error_file = isset( $error['file'] ) ? wp_normalize_path( (string) $error['file'] ) : '';
		$matches    = false;
		foreach ( $data['roots'] ?? array() as $root ) {
			$root = wp_normalize_path( (string) $root );
			if ( '' !== $error_file && '' !== $root && str_starts_with( $error_file, rtrim( $root, '/' ) . '/' ) ) {
				$matches = true;
				break;
			}
		}
		foreach ( $data['files'] ?? array() as $file ) {
			if ( wp_normalize_path( (string) $file ) === $error_file ) {
				$matches = true;
				break;
			}
		}
		if ( ! $matches ) {
			$content    = wp_normalize_path( WP_CONTENT_DIR );
			$in_content = str_starts_with( $error_file, $content . '/plugins/' ) || str_starts_with( $error_file, $content . '/themes/' );
			$own_plugin = str_contains( $error_file, '/plugins/wp-ai-agent/' );
			if ( $age >= 0 && $age < WP_AI_AGENT_GUARD_WINDOW && $in_content && ! $own_plugin ) {
				$matches = true;
			}
		}
		if ( ! $matches ) {
			return;
		}

		$snapshot = (string) $data['snapshot'];
		$manifest = $snapshot . '/manifest.json';
		if ( ! is_readable( $manifest ) ) {
			return;
		}
		$decoded = json_decode( (string) file_get_contents( $manifest ), true );
		if ( ! is_array( $decoded ) ) {
			return;
		}

		$root     = wp_normalize_path( WP_CONTENT_DIR );
		$restored = array();
		foreach ( $decoded['files'] ?? array() as $relative => $info ) {
			if ( ! is_string( $relative ) || ! is_array( $info ) || str_contains( $relative, '..' ) ) {
				continue;
			}
			$dest = wp_normalize_path( $root . '/' . $relative );
			if ( ! str_starts_with( $dest, $root . '/' ) ) {
				continue;
			}
			if ( empty( $info['existed'] ) ) {
				if ( is_file( $dest ) ) {
					@unlink( $dest );
					$restored[] = $dest;
				}
				continue;
			}
			$src = $snapshot . '/' . (string) ( $info['snapshot'] ?? '' );
			if ( is_file( $src ) ) {
				if ( ! is_dir( dirname( $dest ) ) ) {
					mkdir( dirname( $dest ), 0755, true );
				}
				copy( $src, $dest );
				$restored[] = $dest;
			}
		}

		// The next request must run the restored files, not the cached broken ones.
		foreach ( $restored as $file ) {
			if ( function_exists( 'wp_opcache_invalidate' ) ) {
				wp_opcache_invalidate( $file, true );
			} else {
				wp_ai_agent_guard_invalidate( $file );
			}
			if ( function_exists( 'do_action' ) ) {
				do_action( 'wp_ai_agent_file_written', $file );
			}
		}
		if ( $restored ) {
			$pending_file = $dir . '/opcache-pending.json';
			$pending      = is_readable( $pending_file ) ? json_decode( (string) file_get_contents( $pending_file ), true ) : array();
			$pending      = is_array( $pending ) ? $pending : array();
			foreach ( $restored as $file ) {
				$pending[ $file ] = time();
			}
			$tmp = $pending_file . '.' . getmypid() . '.tmp';
			if ( false !== file_put_contents( $tmp, (string) wp_json_encode( $pending ) ) ) {
				@rename( $tmp, $pending_file );
			}
		}

		global $wpdb;
		if ( isset( $wpdb ) && $wpdb instanceof wpdb && ! empty( $data['change_set_id'] ) ) {
			$table = $wpdb->prefix . 'wpaa_change_sets';
			$wpdb->update(
				$table,
				array(
					'status'         => 'rolled_back',
					'rolled_back_at' => gmdate( 'Y-m-d H:i:s' ),
					'error_message'  => 'The fatal-error guard rolled this change back after a white screen.',
				),
				array( 'id' => (int) $data['change_set_id'] ),
				array( '%s', '%s', '%s' ),
				array( '%d' )
			);
		}

		file_put_contents(
			$dir . '/rollback-marker.json',
			wp_json_encode(
				array(
					'change_set_id' => (int) ( $data['change_set_id'] ?? 0 ),
					'error'         => (string) ( $error['message'] ?? '' ),
					'file'          => $error_file,
					'time'          => time(),
				)
			)
		);
		@unlink( $state );
	}
);
