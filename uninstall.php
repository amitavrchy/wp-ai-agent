<?php
/**
 * Uninstall WP AI Agent.
 *
 * @package WP_AI_Agent
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$autoload = __DIR__ . '/vendor/autoload.php';
if ( is_readable( $autoload ) ) {
	require_once $autoload;
}

if ( class_exists( \CodeSaucer\WpAiAgent\Activator::class ) ) {
	\CodeSaucer\WpAiAgent\Activator::uninstall();
}
