<?php
/**
 * Plugin Name:       WP AI Agent
 * Plugin URI:        https://github.com/codesaucer/wp-ai-agent
 * Description:       AI changes your WordPress site, but never breaks it. An admin agent that plans, previews, and applies changes with backups and automatic rollback.
 * Version:           0.1.0
 * Requires at least: 6.5
 * Requires PHP:      8.0
 * Author:            Amitav Roy Chowdhury
 * Author URI:        https://github.com/codesaucer
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wp-ai-agent
 * Domain Path:       /languages
 *
 * @package WP_AI_Agent
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WP_AI_AGENT_VERSION', '0.1.0' );
define( 'WP_AI_AGENT_FILE', __FILE__ );
define( 'WP_AI_AGENT_DIR', plugin_dir_path( __FILE__ ) );
define( 'WP_AI_AGENT_URL', plugin_dir_url( __FILE__ ) );

$wpaa_autoload = WP_AI_AGENT_DIR . 'vendor/autoload.php';
if ( is_readable( $wpaa_autoload ) ) {
	require_once $wpaa_autoload;
}

if ( class_exists( \CodeSaucer\WpAiAgent\Activator::class ) ) {
	register_activation_hook( __FILE__, array( \CodeSaucer\WpAiAgent\Activator::class, 'activate' ) );
	register_deactivation_hook( __FILE__, array( \CodeSaucer\WpAiAgent\Activator::class, 'deactivate' ) );

	add_action(
		'plugins_loaded',
		static function () {
			\CodeSaucer\WpAiAgent\Plugin::instance()->boot();
		}
	);
} else {
	add_action(
		'admin_notices',
		static function () {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			echo '<div class="notice notice-error"><p>';
			echo esc_html__( 'WP AI Agent needs its Composer dependencies. From the plugin directory run: composer install', 'wp-ai-agent' );
			echo '</p></div>';
		}
	);
}
