<?php
/**
 * wp-admin screen.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One menu item. The UI is a React app built with @wordpress/scripts.
 */
class AdminPage {

	/**
	 * Hooks.
	 */
	public function hooks(): void {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'assets' ) );
	}

	/**
	 * Top-level menu, administrators only.
	 */
	public function menu(): void {
		add_menu_page(
			__( 'WP AI Agent', 'wp-ai-agent' ),
			__( 'WP AI Agent', 'wp-ai-agent' ),
			'manage_options',
			'wp-ai-agent',
			array( $this, 'render' ),
			'dashicons-shield',
			58
		);
	}

	/**
	 * Render the mount node.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to use WP AI Agent.', 'wp-ai-agent' ) );
		}
		echo '<div class="wrap"><h1 class="screen-reader-text">';
		echo esc_html__( 'WP AI Agent', 'wp-ai-agent' );
		echo '</h1><div id="wpaa-app"></div></div>';
	}

	/**
	 * Scripts and styles on this screen only.
	 *
	 * @param string $hook Current admin page.
	 */
	public function assets( string $hook ): void {
		if ( 'toplevel_page_wp-ai-agent' !== $hook ) {
			return;
		}

		$asset_path = WP_AI_AGENT_DIR . 'build/index.asset.php';
		if ( ! is_readable( $asset_path ) ) {
			add_action(
				'admin_notices',
				static function () {
					echo '<div class="notice notice-warning"><p>';
					echo esc_html__( 'WP AI Agent’s admin script has not been built. From the plugin directory run npm install and npm run build.', 'wp-ai-agent' );
					echo '</p></div>';
				}
			);
			return;
		}

		$asset = include $asset_path;
		if ( ! is_array( $asset ) ) {
			return;
		}

		wp_enqueue_script(
			'wp-ai-agent-admin',
			WP_AI_AGENT_URL . 'build/index.js',
			$asset['dependencies'],
			$asset['version'],
			true
		);
		wp_add_inline_script(
			'wp-ai-agent-admin',
			'window.wpAiAgent = ' . wp_json_encode(
				array(
					'root'  => esc_url_raw( rest_url( 'wp-ai-agent/v1' ) ),
					'nonce' => wp_create_nonce( 'wp_rest' ),
				)
			) . ';',
			'before'
		);

		$style = 'build/style-index.css';
		if ( ! is_readable( WP_AI_AGENT_DIR . $style ) ) {
			$style = 'build/index.css';
		}
		if ( is_readable( WP_AI_AGENT_DIR . $style ) ) {
			wp_enqueue_style(
				'wp-ai-agent-admin',
				WP_AI_AGENT_URL . $style,
				array( 'wp-components' ),
				$asset['version']
			);
		}
	}
}
