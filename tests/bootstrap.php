<?php
/**
 * Loads WordPress for the plugin test suite.
 *
 * @package WP_AI_Agent
 */

$candidates = array();
$env_root   = getenv( 'WP_ROOT' );
if ( is_string( $env_root ) && '' !== $env_root ) {
	$candidates[] = rtrim( $env_root, '/\\' ) . '/wp-load.php';
}
$candidates[] = dirname( __DIR__, 4 ) . '/wp-load.php';
$candidates[] = '/var/www/html/wp-load.php';

$loaded = false;
foreach ( $candidates as $file ) {
	if ( is_readable( $file ) ) {
		require $file;
		$loaded = true;
		break;
	}
}

if ( ! $loaded ) {
	fwrite( STDERR, "WordPress was not found. Set WP_ROOT or run PHPUnit inside the Docker site.\n" );
	exit( 1 );
}

require_once ABSPATH . 'wp-admin/includes/plugin.php';

if ( ! is_plugin_active( 'wp-ai-agent/wp-ai-agent.php' ) ) {
	activate_plugin( 'wp-ai-agent/wp-ai-agent.php' );
}

wp_set_current_user( 1 );
