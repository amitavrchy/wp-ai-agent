<?php
/**
 * Plugin bootstrap.
 *
 * @package WP_AI_Agent
 */

declare(strict_types=1);

namespace CodeSaucer\WpAiAgent;

use CodeSaucer\WpAiAgent\Admin\AdminPage;
use CodeSaucer\WpAiAgent\Admin\LicensePage;
use CodeSaucer\WpAiAgent\Licensing\Gate;
use CodeSaucer\WpAiAgent\Licensing\LicenseManager;
use CodeSaucer\WpAiAgent\Licensing\Trial;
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

		// Safety features are NOT gated by the license or trial. They protect changes
		// that were already applied, so turning them off after a trial ends could leave
		// a site broken: the mu-plugin fatal-error guard, rollback-marker sync, and
		// patch re-apply after plugin/theme upgrades always run.
		Activator::install_guard();
		( new Pipeline() )->sync_guard();
		( new PatchManager() )->hooks();

		// Premium features check Access::premium() themselves (REST, AJAX, agent, tools, pipeline, export, debug).
		( new AdminPage() )->hooks();
		( new LicensePage() )->hooks();
		( new Controller() )->hooks();
		( new DebugCenter() )->hooks();
		( new Gate() )->hooks();

		add_action( LicenseManager::CRON_HOOK, array( LicenseManager::class, 'cron' ) );
		add_action(
			'admin_init',
			static function () {
				// Start the trial if it is missing (and heal deleted copies), and keep the daily check scheduled.
				( new Trial() )->ensure_started();
				LicenseManager::schedule();
			}
		);

		add_action(
			'init',
			static function () {
				load_plugin_textdomain( 'wp-ai-agent', false, dirname( plugin_basename( WP_AI_AGENT_FILE ) ) . '/languages' );
			}
		);
	}
}
