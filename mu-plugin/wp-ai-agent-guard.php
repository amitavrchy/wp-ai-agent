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
			$age        = time() - (int) ( $data['applied_at'] ?? 0 );
			$content    = wp_normalize_path( WP_CONTENT_DIR );
			$in_content = str_starts_with( $error_file, $content . '/plugins/' ) || str_starts_with( $error_file, $content . '/themes/' );
			$own_plugin = str_contains( $error_file, '/plugins/wp-ai-agent/' );
			if ( $age >= 0 && $age < 180 && $in_content && ! $own_plugin ) {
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

		$root = wp_normalize_path( WP_CONTENT_DIR );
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
				}
				continue;
			}
			$src = $snapshot . '/' . (string) ( $info['snapshot'] ?? '' );
			if ( is_file( $src ) ) {
				if ( ! is_dir( dirname( $dest ) ) ) {
					mkdir( dirname( $dest ), 0755, true );
				}
				copy( $src, $dest );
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
