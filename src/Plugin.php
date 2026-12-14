<?php
/**
 * Plugin bootstrap.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent;

use CodeSaucer\WpAiAgent\Admin\AdminPage;
use CodeSaucer\WpAiAgent\Changes\PatchManager;
use CodeSaucer\WpAiAgent\Changes\Pipeline;
use CodeSaucer\WpAiAgent\Debug\DebugCenter;
use CodeSaucer\WpAiAgent\Rest\Controller;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wires the admin screen, REST API, patch re-apply, and the fatal-error guard.
 */
class Plugin {

	private static ?self $instance = null;

	/**
	 * Singleton.
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register hooks.
	 */
	public function boot(): void {
		Database::maybe_upgrade();
		Activator::install_guard();
		( new Pipeline() )->sync_guard();
		( new AdminPage() )->hooks();
		( new Controller() )->hooks();
		( new PatchManager() )->hooks();
		( new DebugCenter() )->hooks();

		add_action(
			'init',
			static function () {
				load_plugin_textdomain( 'wp-ai-agent', false, dirname( plugin_basename( WP_AI_AGENT_FILE ) ) . '/languages' );
			}
		);
	}
}
