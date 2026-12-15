<?php
/**
 * wp-admin screen.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent\Admin;

use CodeSaucer\WpAiAgent\Licensing\Access;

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
		add_submenu_page(
			'wp-ai-agent',
			__( 'WP AI Agent', 'wp-ai-agent' ),
			__( 'Agent', 'wp-ai-agent' ),
			'manage_options',
			'wp-ai-agent',
			array( $this, 'render' )
		);
		( new LicensePage() )->menu();
	}

	/**
	 * Render the mount node, or a locked panel when premium is paused.
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to use WP AI Agent.', 'wp-ai-agent' ) );
		}
		if ( ! Access::premium() ) {
			$this->render_locked();
			return;
		}
		echo '<div class="wrap"><h1 class="screen-reader-text">';
		echo esc_html__( 'WP AI Agent', 'wp-ai-agent' );
		echo '</h1><div id="wpaa-app"></div></div>';
	}

	/**
	 * Locked panel with an upgrade link. The React app is not loaded.
	 */
	private function render_locked(): void {
		echo '<div class="wrap"><h1>' . esc_html__( 'WP AI Agent', 'wp-ai-agent' ) . '</h1>';
		echo '<div style="background:#fff;border:1px solid #c3c4c7;border-left:4px solid #dba617;border-radius:4px;padding:20px 24px;max-width:760px;margin-top:16px">';
		echo '<h2 style="margin-top:0"><span class="dashicons dashicons-lock" aria-hidden="true"></span> ' . esc_html__( 'Premium features are paused', 'wp-ai-agent' ) . '</h2>';
		echo '<p>' . esc_html__( 'Your free trial has ended or your license is not active. The AI agent, staging and applying changes, GitHub export, and debug capture are paused until you upgrade.', 'wp-ai-agent' ) . '</p>';
		echo '<p>' . esc_html__( 'Your site and data are untouched: earlier changes stay in place, and the fatal-error guard and patch re-apply after updates keep protecting them.', 'wp-ai-agent' ) . '</p>';
		echo '<p><a class="button button-primary button-hero" href="' . esc_url( Access::upgrade_url() ) . '">' . esc_html__( 'Upgrade or activate a license', 'wp-ai-agent' ) . '</a></p>';
		echo '</div></div>';
	}

	/**
	 * Scripts and styles on this screen only.
	 *
	 * @param string $hook Current admin page.
	 */
	public function assets( string $hook ): void {
		if ( 'toplevel_page_wp-ai-agent' !== $hook || ! Access::premium() ) {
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
